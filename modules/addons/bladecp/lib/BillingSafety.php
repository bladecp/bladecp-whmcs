<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Bladecp;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Helpers\CommercialEntitlement;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Billing safety of the BladeCP catalog and services in this WHMCS.
 *
 * Reading never changes anything. A paid product set up "on order" is
 * created before its invoice is paid. The module refuses to deliver a paid
 * Vibe plan in that case; a server is created. This class lets an
 * administrator move each group of products, Vibe or servers, to "on
 * payment" in its own explicit action, with a backup of the previous setting
 * and a revert. Servers never move by themselves: delivering a server before
 * payment can be the administrator's policy.
 */
final class BillingSafety
{
    public const BACKUP = 'billing_safety_autosetup_backup';
    public const SCAN = 'billing_safety_scan';
    public const VIBE = 'vibe';
    public const SERVERS = 'servers';
    /** Services read in one scan; larger catalogs report a partial count. */
    public const SCAN_LIMIT = 5000;
    /** Services the report keeps for the administrator to open. */
    public const SCAN_SHOWN = 50;

    /**
     * Paid BladeCP products that WHMCS sets up on order.
     *
     * @return array{vibe:list<array{id:int,name:string}>,infra:list<array{id:int,name:string,type:string}>,backup:array<int,string>}
     */
    public static function inventory(): array
    {
        $vibe = [];
        $infra = [];
        foreach (self::paidOnOrder() as $product) {
            if ($product['type'] === 'vibe') {
                $vibe[] = ['id' => $product['id'], 'name' => $product['name']];
            } else {
                $infra[] = $product;
            }
        }
        return ['vibe' => $vibe, 'infra' => $infra, 'backup' => self::backup()];
    }

    /**
     * Moves the paid products of one group (Vibe or servers) set up on order
     * to "on payment". Only a product still on order changes, so a repeated
     * or concurrent call changes nothing twice. Called after the admin
     * permission and CSRF checks.
     *
     * @return array{ok:bool,changed:int}
     */
    public static function apply(string $group): array
    {
        $changed = 0;
        if (!in_array($group, [self::VIBE, self::SERVERS], true)) {
            return ['ok' => false, 'changed' => 0];
        }
        try {
            foreach (self::paidOnOrder() as $product) {
                if (($product['type'] === 'vibe') !== ($group === self::VIBE)) {
                    continue;
                }
                if (!self::remember($product['id'], 'order')) {
                    return ['ok' => false, 'changed' => $changed];
                }
                $updated = Capsule::table('tblproducts')->where('id', $product['id'])
                    ->where('autosetup', 'order')->update(['autosetup' => 'payment']);
                if ((int) $updated > 0) {
                    $changed++;
                    self::log('BladeCP billing safety: paid product #' . $product['id'] . ' now sets up after the first payment (it was set up on order).');
                }
            }
            return ['ok' => true, 'changed' => $changed];
        } catch (\Throwable) {
            return ['ok' => false, 'changed' => $changed];
        }
    }

    /**
     * Restores "on order" on the products this module moved, when they are
     * still "on payment". A product an administrator changed since then is
     * left as it is. The backup is cleared either way.
     *
     * @return array{ok:bool,restored:int,kept:int}
     */
    public static function revert(): array
    {
        $restored = 0;
        $kept = 0;
        try {
            foreach (self::backup() as $productId => $previous) {
                $updated = Capsule::table('tblproducts')->where('id', $productId)
                    ->where('autosetup', 'payment')->update(['autosetup' => $previous]);
                if ((int) $updated > 0) {
                    $restored++;
                    self::log('BladeCP billing safety: product #' . $productId . ' sets up on order again (reverted by an administrator).');
                } else {
                    $kept++;
                }
            }
            return ['ok' => self::write(self::BACKUP, '{}'), 'restored' => $restored, 'kept' => $kept];
        } catch (\Throwable) {
            return ['ok' => false, 'restored' => $restored, 'kept' => $kept];
        }
    }

    /**
     * Keeps the first known setting of a product before the module changed
     * it, so a revert restores what the administrator had.
     */
    public static function remember(int $productId, string $previous): bool
    {
        if ($productId <= 0 || !in_array($previous, ['order', 'payment', 'on', ''], true)) {
            return false;
        }
        $backup = self::backup();
        if (array_key_exists($productId, $backup)) {
            return true;
        }
        $backup[$productId] = $previous;
        return self::write(self::BACKUP, (string) json_encode((object) $backup));
    }

    /** @return array<int,string> product id => setup setting before the module changed it */
    public static function backup(): array
    {
        $decoded = json_decode(self::read(self::BACKUP) ?? '', true);
        $backup = [];
        if (is_array($decoded)) {
            foreach ($decoded as $productId => $previous) {
                if (ctype_digit((string) $productId) && (int) $productId > 0
                    && is_string($previous) && in_array($previous, ['order', 'payment', 'on', ''], true)) {
                    $backup[(int) $productId] = $previous;
                }
            }
        }
        return $backup;
    }

    /**
     * Counts the Active paid Vibe services that have no commercial right in
     * WHMCS. Nothing changes: the report keeps counts per reason and the
     * first service ids, never a name, e-mail or amount.
     *
     * @return array{ok:bool,at:int,checked:int,unentitled:int,reasons:array<string,int>,services:list<array{serviceId:int,clientId:int}>,partial:bool}
     */
    public static function scan(?int $now = null): array
    {
        $report = ['ok' => false, 'at' => $now ?? time(), 'checked' => 0, 'unentitled' => 0, 'reasons' => [], 'services' => [], 'partial' => false];
        try {
            $productIds = [];
            foreach (self::bladecpProducts() as $product) {
                if ($product['type'] === 'vibe' && !$product['free']) {
                    $productIds[] = $product['id'];
                }
            }
            if ($productIds !== []) {
                $rows = Capsule::table('tblhosting')->whereIn('packageid', $productIds)->where('domainstatus', 'Active')
                    ->orderBy('id')->limit(self::SCAN_LIMIT + 1)->get(['id', 'userid']);
                foreach ($rows as $row) {
                    if ($report['checked'] >= self::SCAN_LIMIT) {
                        $report['partial'] = true;
                        break;
                    }
                    $report['checked']++;
                    $decision = CommercialEntitlement::forService((int) ($row->id ?? 0));
                    if ($decision['allowed']) {
                        continue;
                    }
                    $report['unentitled']++;
                    $report['reasons'][$decision['reason']] = ($report['reasons'][$decision['reason']] ?? 0) + 1;
                    if (count($report['services']) < self::SCAN_SHOWN) {
                        $report['services'][] = ['serviceId' => (int) ($row->id ?? 0), 'clientId' => (int) ($row->userid ?? 0)];
                    }
                }
            }
            $report['ok'] = true;
        } catch (\Throwable) {
            $report['ok'] = false;
        }
        if ($report['ok']) {
            self::write(self::SCAN, (string) json_encode($report));
            self::log('BladeCP billing safety: ' . $report['checked'] . ' active paid Vibe service(s) checked, '
                . $report['unentitled'] . ' without a commercial right in WHMCS.');
        }
        return $report;
    }

    /** @return array{at:int,checked:int,unentitled:int,reasons:array<string,int>,services:list<array{serviceId:int,clientId:int}>,partial:bool}|null */
    public static function lastScan(): ?array
    {
        $decoded = json_decode(self::read(self::SCAN) ?? '', true);
        if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            return null;
        }
        $reasons = [];
        foreach ((array) ($decoded['reasons'] ?? []) as $reason => $count) {
            if (is_string($reason) && preg_match('/^[a-z_]{1,32}$/D', $reason) === 1 && is_int($count)) {
                $reasons[$reason] = $count;
            }
        }
        $services = [];
        foreach ((array) ($decoded['services'] ?? []) as $service) {
            $serviceId = (int) ($service['serviceId'] ?? 0);
            $clientId = (int) ($service['clientId'] ?? 0);
            if ($serviceId > 0 && $clientId > 0) {
                $services[] = ['serviceId' => $serviceId, 'clientId' => $clientId];
            }
        }
        return [
            'at' => (int) ($decoded['at'] ?? 0),
            'checked' => (int) ($decoded['checked'] ?? 0),
            'unentitled' => (int) ($decoded['unentitled'] ?? 0),
            'reasons' => $reasons,
            'services' => array_slice($services, 0, self::SCAN_SHOWN),
            'partial' => ($decoded['partial'] ?? false) === true,
        ];
    }

    /** @return list<array{id:int,name:string,type:string}> */
    private static function paidOnOrder(): array
    {
        $products = [];
        foreach (self::bladecpProducts() as $product) {
            if (!$product['free'] && $product['autosetup'] === 'order') {
                $products[] = ['id' => $product['id'], 'name' => $product['name'], 'type' => $product['type']];
            }
        }
        return $products;
    }

    /** @return list<array{id:int,name:string,type:string,free:bool,autosetup:string}> */
    private static function bladecpProducts(): array
    {
        $products = [];
        foreach (Capsule::table('tblproducts')->where('servertype', 'bladecp')->orderBy('id')->get() as $row) {
            $id = (int) ($row->id ?? 0);
            if ($id <= 0) {
                continue;
            }
            $products[] = [
                'id' => $id,
                'name' => trim((string) ($row->name ?? '')),
                'type' => strtolower(trim((string) ($row->configoption1 ?? ''))),
                'free' => strtolower(trim((string) ($row->paytype ?? ''))) === 'free',
                'autosetup' => strtolower(trim((string) ($row->autosetup ?? ''))),
            ];
        }
        return $products;
    }

    private static function read(string $setting): ?string
    {
        try {
            $value = Capsule::table('tbladdonmodules')->where('module', 'bladecp')->where('setting', $setting)->value('value');
            return is_string($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function write(string $setting, string $value): bool
    {
        try {
            $query = Capsule::table('tbladdonmodules')->where('module', 'bladecp')->where('setting', $setting);
            if ($query->exists()) {
                $query->update(['value' => $value]);
            } else {
                Capsule::table('tbladdonmodules')->insert(['module' => 'bladecp', 'setting' => $setting, 'value' => $value]);
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function log(string $message): void
    {
        try {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        } catch (\Throwable) {
            // The result is shown even without the activity log.
        }
    }
}
