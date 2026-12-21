<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Bladecp;

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Bladecp\FastDeploy\Commercial;
use WHMCS\Module\Server\Bladecp\Usage\SettlementRunner;
use WHMCS\Module\Server\Bladecp\Usage\UsageMail;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;
use WHMCS\Module\Server\Bladecp\Usage\UsageText;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Webhooks of the GPU and AI products. The module is a messenger: BladeCP
 * measures and cuts; these notices only reflect the state in WHMCS, send the
 * customer the money and price emails, and pull the settlement queue.
 */
final class UsageWebhook
{
    private const PREFIXES = ['usage.', 'partner.wallet.', 'gpu.instance.', 'ai.key.'];
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** @var (callable(int):array<string,int>)|null tests replace the settlement run */
    public static $settlementRunner = null;

    public static function handles(string $payload): bool
    {
        $json = json_decode($payload, true);
        $type = is_array($json) ? (string) ($json['type'] ?? '') : '';
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{event:?array{event:string,eventUuid:string,resourceId:string,resourceVersion:?string,data:array<string,mixed>},error:string}
     */
    public static function parse(string $payload): array
    {
        $json = json_decode($payload, true);
        if (!is_array($json) || !is_array($json['data'] ?? null)) {
            return ['event' => null, 'error' => 'invalid_payload'];
        }
        $type = (string) ($json['type'] ?? '');
        $id = strtolower(trim((string) ($json['id'] ?? '')));
        $data = $json['data'];
        if (preg_match('/^[a-z]+(\.[a-z_]+){1,3}$/', $type) !== 1 || preg_match(self::UUID, $id) !== 1) {
            return ['event' => null, 'error' => 'invalid_event_id'];
        }
        $account = strtolower(trim((string) ($data['usageAccountUuid'] ?? '')));
        $partner = trim((string) ($data['partnerUuid'] ?? ''));
        if ($account !== '' && preg_match(self::UUID, $account) !== 1) {
            return ['event' => null, 'error' => 'invalid_usage_account'];
        }
        if ($account === '' && $partner === '') {
            return ['event' => null, 'error' => 'invalid_usage_event_context'];
        }
        // Only account events order themselves by version; the other kinds
        // carry the version of the account and must never be dropped by it.
        $version = null;
        if (str_starts_with($type, 'usage.account.') && isset($data['resourceVersion'])) {
            if (!is_int($data['resourceVersion']) || $data['resourceVersion'] < 1) {
                return ['event' => null, 'error' => 'invalid_resource_version'];
            }
            $version = (string) $data['resourceVersion'];
        }
        $resource = str_starts_with($type, 'usage.account.') ? 'usage-account:' . $account
            : ($account !== '' ? 'usage-notice:' . $account : 'usage-partner:' . substr($partner, 0, 64));
        return ['event' => [
            'event' => $type,
            'eventUuid' => $id,
            'resourceId' => $resource,
            'resourceVersion' => $version,
            'data' => $data,
        ], 'error' => ''];
    }

    /**
     * @param array{event:string,data:array<string,mixed>} $event
     * @return array{ok:bool,reason:string}
     */
    public static function apply(array $event, int $serverId): array
    {
        $type = $event['event'];
        $data = $event['data'];
        try {
            return match (true) {
                $type === 'usage.account.created', $type === 'usage.account.updated' => self::accountChanged($data, $serverId),
                $type === 'usage.account.suspended' => self::reflect($data, $serverId, 'Suspended', 'suspended'),
                $type === 'usage.account.reactivated' => self::reflect($data, $serverId, 'Active', 'active'),
                $type === 'usage.account.terminated' => ($data['status'] ?? '') === 'terminating'
                    ? self::reflect($data, $serverId, null, 'terminating')
                    : self::reflect($data, $serverId, 'Terminated', 'terminated'),
                $type === 'usage.ceiling.low' => self::ceilingMail($data, $serverId, UsageMail::LOW, 'low'),
                $type === 'usage.ceiling.exhausted' => self::ceilingMail($data, $serverId, UsageMail::EXHAUSTED, 'exhausted'),
                $type === 'usage.ceiling.restored' => self::ceilingState($data, 'ok'),
                $type === 'usage.ceiling.stale' => self::ceilingStale($data, $serverId),
                $type === 'usage.settlements.ready' => self::settlements($serverId),
                $type === 'usage.catalog.changed' => self::catalogChanged($data, $serverId),
                str_starts_with($type, 'partner.wallet.') => self::wallet($type, $data, $serverId),
                default => ['ok' => false, 'reason' => 'not-actionable'],
            };
        } catch (\Throwable) {
            return ['ok' => false, 'reason' => 'apply_failed'];
        }
    }

    /** Records an account created or changed when the API answer was lost. */
    private static function accountChanged(array $data, int $serverId): array
    {
        $uuid = strtolower((string) ($data['usageAccountUuid'] ?? ''));
        $touched = false;
        foreach (self::services($data, $serverId) as $capability => $service) {
            $local = UsageStore::service((int) $service->id);
            if ($local !== null && trim((string) ($local['usage_account_uuid'] ?? '')) !== '' && $local['usage_account_uuid'] !== $uuid) {
                continue;
            }
            $status = is_array($data['capabilities'][$capability] ?? null) ? (string) ($data['capabilities'][$capability]['status'] ?? '') : '';
            $state = in_array($status, ['active', 'suspended', 'terminating', 'terminated'], true) ? $status : (string) ($local['state'] ?? 'active');
            $currency = strtoupper((string) ($data['currency'] ?? (UsageStore::account($uuid)['currency'] ?? '')));
            if ($currency !== '') {
                UsageStore::saveAccount($uuid, (int) $service->userid, $serverId, $currency);
            }
            UsageStore::saveService((int) $service->id, (int) $service->userid, $serverId, $capability, $uuid, $state);
            $touched = true;
        }
        return $touched ? ['ok' => true, 'reason' => ''] : ['ok' => false, 'reason' => 'not-actionable'];
    }

    /** Reflects a lifecycle change on the WHMCS service; never reopens a closed one. */
    private static function reflect(array $data, int $serverId, ?string $whmcsStatus, string $localState): array
    {
        $only = $data['capability'] ?? null;
        $services = self::services($data, $serverId);
        if (is_string($only) && $only !== '') {
            $services = array_intersect_key($services, [$only => true]);
        }
        if ($services === []) {
            return ['ok' => false, 'reason' => 'not-actionable'];
        }
        $changed = false;
        foreach ($services as $service) {
            $current = (string) ($service->domainstatus ?? '');
            if ($whmcsStatus !== null && !WebhookReceiver::mayLeave($current, $whmcsStatus)) {
                continue;
            }
            UsageStore::setServiceState((int) $service->id, $localState);
            if ($whmcsStatus !== null && strcasecmp($current, $whmcsStatus) !== 0) {
                Capsule::table('tblhosting')->where('id', (int) $service->id)->update(['domainstatus' => $whmcsStatus]);
            }
            $changed = true;
        }
        return $changed ? ['ok' => true, 'reason' => ''] : ['ok' => false, 'reason' => 'terminal-service'];
    }

    private static function ceilingMail(array $data, int $serverId, string $kind, string $state): array
    {
        $uuid = strtolower((string) ($data['usageAccountUuid'] ?? ''));
        UsageStore::setCeilingState($uuid, $state);
        $clientId = self::clientId($data, $serverId);
        if ($clientId <= 0) {
            return ['ok' => false, 'reason' => 'not-actionable'];
        }
        $locale = UsageText::clientLocale($clientId);
        $currency = (string) ($data['currency'] ?? '');
        $available = UsageText::money(max(0, (int) ($data['availableMicros'] ?? 0)), $currency, $locale);
        $hours = isset($data['hoursLeft']) && is_numeric($data['hoursLeft']) ? max(0, (int) floor((float) $data['hoursLeft'])) : null;
        $machines = max(0, (int) ($data['hibernatedMachines'] ?? 0));
        $replace = $kind === UsageMail::LOW
            ? ['available' => $available, 'hours' => (int) $hours]
            : ['machines' => $machines];
        $serviceId = UsageMail::serviceFor($clientId, $serverId);
        $vars = UsageMail::vars(
            $serviceId,
            $available,
            $kind === UsageMail::LOW && $hours !== null ? (string) $hours : '',
            $kind === UsageMail::EXHAUSTED ? (string) $machines : ''
        );
        // A failed email is not retried by BladeCP: WHMCS keeps it in its log.
        UsageMail::send($clientId, $kind, $replace, $vars, $serviceId);
        return ['ok' => true, 'reason' => ''];
    }

    private static function ceilingState(array $data, string $state): array
    {
        UsageStore::setCeilingState(strtolower((string) ($data['usageAccountUuid'] ?? '')), $state);
        return ['ok' => true, 'reason' => ''];
    }

    /** BladeCP has not heard from this WHMCS: report again at the next minute. */
    private static function ceilingStale(array $data, int $serverId): array
    {
        $uuid = strtolower((string) ($data['usageAccountUuid'] ?? ''));
        UsageStore::setCeilingState($uuid, 'stale');
        $clientId = self::clientId($data, $serverId);
        if ($clientId > 0) {
            UsageStore::markClientDirty($clientId);
        }
        self::setting('usage_ceiling_stale_' . $serverId, (string) time());
        return ['ok' => true, 'reason' => ''];
    }

    /** Pulls the queue now; the minute cron does it anyway if this run is busy. */
    private static function settlements(int $serverId): array
    {
        if (is_callable(self::$settlementRunner)) {
            (self::$settlementRunner)($serverId);
            return ['ok' => true, 'reason' => ''];
        }
        $release = Commercial::lock('cron:usage_settlements', 0);
        if ($release === null) {
            return ['ok' => true, 'reason' => ''];
        }
        try {
            SettlementRunner::run(microtime(true) + 20, $serverId);
        } finally {
            $release();
        }
        return ['ok' => true, 'reason' => ''];
    }

    /** One price email per customer whose live service the change touches. */
    private static function catalogChanged(array $data, int $serverId): array
    {
        $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
        /** @var array<string, list<array{kind:string,subject:string,at:int|null}>> $byCapability */
        $byCapability = ['gpu' => [], 'ai' => []];
        foreach ($changes as $change) {
            if (!is_array($change)) {
                continue;
            }
            $kind = (string) ($change['kind'] ?? '');
            $subject = (string) ($change['subject'] ?? '');
            $capability = match ($kind) {
                'gpu_price', 'flavor_removed' => 'gpu',
                'ai_price', 'model_retiring' => 'ai',
                'margin' => in_array($subject, ['gpu', 'ai'], true) ? $subject : null,
                default => null,
            };
            if ($capability === null) {
                continue;
            }
            $at = strtotime((string) ($change['effectiveFrom'] ?? ''));
            $byCapability[$capability][] = ['kind' => $kind, 'subject' => $subject, 'at' => $at === false ? null : $at];
        }
        if ($byCapability['gpu'] === [] && $byCapability['ai'] === []) {
            return ['ok' => false, 'reason' => 'not-actionable'];
        }
        /** @var array<int, array{capabilities: list<string>, changes: list<array{kind:string,subject:string,at:int|null}>}> $clients */
        $clients = [];
        foreach (['gpu', 'ai'] as $capability) {
            if ($byCapability[$capability] === []) {
                continue;
            }
            foreach (Capsule::table(UsageStore::SERVICES)->where('server_id', $serverId)->where('capability', $capability)->get(['client_id', 'state']) as $row) {
                if (!in_array((string) $row->state, ['active', 'suspended'], true)) {
                    continue;
                }
                $clientId = (int) $row->client_id;
                $clients[$clientId] ??= ['capabilities' => [], 'changes' => []];
                if (!in_array($capability, $clients[$clientId]['capabilities'], true)) {
                    $clients[$clientId]['capabilities'][] = $capability;
                    array_push($clients[$clientId]['changes'], ...$byCapability[$capability]);
                }
            }
        }
        foreach ($clients as $clientId => $entry) {
            $locale = UsageText::clientLocale($clientId);
            $text = static fn (string $key): string => \WHMCS\Module\Server\Bladecp\Helpers\ClientText::get($key, [], $locale);
            $date = static fn (?int $at): string => $at === null ? '' : gmdate($locale === 'en' ? 'm/d/Y' : 'd/m/Y', $at);
            $first = null;
            $kinds = [];
            $list = [];
            foreach ($entry['changes'] as $change) {
                $kinds[$change['kind']] = $change['kind'];
                if ($change['at'] !== null && ($first === null || $change['at'] < $first)) {
                    $first = $change['at'];
                }
                $subject = $change['kind'] === 'margin' || $change['subject'] === ''
                    ? ($change['kind'] === 'margin' ? $text('usage_title_' . $change['subject']) : $text('usage_mail_kind_' . $change['kind']))
                    : $change['subject'];
                $list[] = ['subject' => $subject, 'effective_from' => $date($change['at'])];
            }
            $items = implode(', ', array_map(static fn (string $kind): string => $text('usage_mail_kind_' . $kind), array_values($kinds)));
            $serviceId = UsageMail::serviceFor($clientId, $serverId, $entry['capabilities']);
            UsageMail::send(
                $clientId,
                UsageMail::PRICE,
                ['date' => $date($first), 'items' => $items],
                UsageMail::vars($serviceId, '', '', '', $list, $date($first)),
                $serviceId
            );
        }
        return ['ok' => true, 'reason' => ''];
    }

    private static function wallet(string $type, array $data, int $serverId): array
    {
        $state = match ($type) {
            'partner.wallet.low' => 'low_' . (($data['level'] ?? '') === 'second' ? 'second' : 'first'),
            'partner.wallet.depleted' => 'depleted',
            'partner.wallet.restored' => 'ok',
            default => null,
        };
        if ($state === null) {
            return ['ok' => false, 'reason' => 'not-actionable'];
        }
        self::setting('usage_wallet_state_' . $serverId, $state . '|' . time());
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * WHMCS services of this server named by the notice, by capability.
     *
     * @return array<string,object>
     */
    private static function services(array $data, int $serverId): array
    {
        $ids = is_array($data['externalServiceIds'] ?? null) ? $data['externalServiceIds'] : [];
        $services = [];
        foreach (['gpu', 'ai'] as $capability) {
            $id = $ids[$capability] ?? null;
            if (!is_string($id) || preg_match('/^[1-9][0-9]*$/', $id) !== 1) {
                continue;
            }
            $row = Capsule::table('tblhosting')->where('id', (int) $id)->where('server', $serverId)->first(['id', 'userid', 'domainstatus']);
            if ($row !== null) {
                $services[$capability] = $row;
            }
        }
        return $services;
    }

    private static function clientId(array $data, int $serverId): int
    {
        $account = UsageStore::account(strtolower((string) ($data['usageAccountUuid'] ?? '')));
        if ($account !== null && (int) $account['server_id'] === $serverId) {
            return (int) $account['client_id'];
        }
        foreach (self::services($data, $serverId) as $service) {
            return (int) $service->userid;
        }
        return 0;
    }

    public static function setting(string $name, ?string $value = null): ?string
    {
        $query = static fn () => Capsule::table('tbladdonmodules')->where('module', 'bladecp')->where('setting', $name);
        if ($value === null) {
            $read = $query()->value('value');
            return is_string($read) ? $read : null;
        }
        if ($query()->exists()) {
            $query()->update(['value' => $value]);
        } else {
            Capsule::table('tbladdonmodules')->insert(['module' => 'bladecp', 'setting' => $name, 'value' => $value]);
        }
        return $value;
    }
}
