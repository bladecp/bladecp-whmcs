<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;
use WHMCS\Module\Server\Bladecp\Helpers\ServerConfig;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Sale guards of the GPU and AI products.
 *
 * Product level (any visitor): Add Funds enabled in WHMCS, a partner wallet
 * that is not empty or frozen, and the capability open in the partner
 * catalog. BladeCP opens GPU and AI models for every active partner on its
 * own; an enrollment error from the API still closes the sale. Customer level (the cart): a currency BladeCP
 * sells in (BRL, USD, EUR) and at most one service of each type per client.
 */
final class UsageSaleGuard
{
    /** @var (callable(int):?UsageApi)|null tests replace the API per product */
    public static $apiFactory = null;

    /** @var array<string,array{eligible:bool,code:string,reason:string}> */
    private static array $cache = [];

    public static function reset(): void
    {
        self::$cache = [];
    }

    /**
     * @return array{eligible:bool,reason:string,code:string,stale:bool,availability:null}
     */
    public static function checkProduct(int $productId, string $capability, ?string $currency = null): array
    {
        $currency = strtoupper(trim((string) ($currency ?? self::defaultCurrency())));
        $key = $productId . ':' . $capability . ':' . $currency;
        $decision = self::$cache[$key] ??= self::decide($productId, $capability, $currency);
        return $decision + ['stale' => $decision['code'] === 'availability_unknown', 'availability' => null];
    }

    /**
     * Customer-facing reason a GPU or AI product cannot go in this cart, or
     * `null` when it can.
     */
    public static function cartError(int $productId, string $capability): ?string
    {
        $clientId = self::currentClientId();
        $currency = $clientId > 0 ? (ClientCredit::read($clientId)['currency'] ?? null) : self::sessionCurrency();
        if ($currency !== null && !in_array(strtoupper($currency), UsageApi::CURRENCIES, true)) {
            return ClientText::get('cart_usage_currency');
        }
        if ($clientId > 0 && self::clientHasCapability($clientId, $capability)) {
            return ClientText::get('cart_usage_duplicate');
        }
        if (self::cartCount($capability) > 1) {
            return ClientText::get('cart_usage_duplicate');
        }
        $decision = self::checkProduct($productId, $capability, $currency);
        return $decision['eligible'] ? null : ClientText::get('cart_unavailable');
    }

    /** A live WHMCS service of the same type for this client. */
    public static function clientHasCapability(int $clientId, string $capability, int $exceptServiceId = 0): bool
    {
        if (UsageStore::liveCapabilityService($clientId, $capability, $exceptServiceId) !== null) {
            return true;
        }
        try {
            $products = [];
            foreach (Capsule::table('tblproducts')->where('servertype', 'bladecp')->where('configoption1', $capability)->get(['id']) as $product) {
                $products[] = (int) $product->id;
            }
            if ($products === []) {
                return false;
            }
            $rows = Capsule::table('tblhosting')->where('userid', $clientId)->whereIn('packageid', $products)->get(['id', 'domainstatus']);
        } catch (\Throwable) {
            return false;
        }
        foreach ($rows as $row) {
            if ((int) $row->id !== $exceptServiceId
                && in_array(strtolower((string) $row->domainstatus), ['pending', 'active', 'suspended'], true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{eligible:bool,code:string,reason:string} */
    private static function decide(int $productId, string $capability, string $currency): array
    {
        if (!ClientCredit::addFundsSettings()['enabled']) {
            return self::no('add_funds_disabled', 'Add Funds is disabled in WHMCS. The customer pays usage with credit.');
        }
        if (!in_array($currency, UsageApi::CURRENCIES, true)) {
            return self::no('currency_not_allowed', 'GPU and AI models are sold only in BRL, USD or EUR.');
        }
        $api = self::api($productId);
        if ($api === null) {
            return self::no('availability_unknown', 'The BladeCP account of this product could not be reached.');
        }
        try {
            $wallet = $api->wallet();
            $state = (string) ($wallet['state'] ?? '');
            if (in_array($state, ['none', 'depleted', 'frozen'], true)) {
                return self::no('partner_wallet_' . $state, 'The partner wallet for GPU and AI models is ' . $state . '.');
            }
            $catalog = $api->catalog($currency);
            $section = is_array($catalog[$capability] ?? null) ? $catalog[$capability] : [];
            if (($section['gate']['open'] ?? false) !== true) {
                return self::no('capability_closed', 'This product is not open for sale in the partner catalog.');
            }
        } catch (\Throwable $error) {
            $code = UsageApi::errorCode($error);
            return in_array($code, ['usage_not_enrolled', 'usage_enrollment_inactive', 'capability_not_enrolled', 'currency_not_allowed', 'not_a_partner', 'first_party_not_allowed'], true)
                ? self::no($code, 'This product is not open for the partner account now (' . $code . ').')
                : self::no('availability_unknown', 'The availability of this product could not be confirmed now.');
        }
        return ['eligible' => true, 'code' => '', 'reason' => ''];
    }

    /** @return array{eligible:false,code:string,reason:string} */
    private static function no(string $code, string $reason): array
    {
        return ['eligible' => false, 'code' => $code, 'reason' => $reason];
    }

    private static function api(int $productId): ?UsageApi
    {
        if (is_callable(self::$apiFactory)) {
            return (self::$apiFactory)($productId);
        }
        $client = ServerConfig::clientForProductId($productId);
        return $client === null ? null : new UsageApi($client);
    }

    private static function currentClientId(): int
    {
        $id = $_SESSION['uid'] ?? 0;
        return is_numeric($id) ? max(0, (int) $id) : 0;
    }

    private static function sessionCurrency(): ?string
    {
        $id = $_SESSION['currency'] ?? null;
        try {
            $query = Capsule::table('tblcurrencies');
            $code = is_numeric($id) && (int) $id > 0
                ? $query->where('id', (int) $id)->value('code')
                : $query->where('default', 1)->value('code');
            return is_string($code) && $code !== '' ? strtoupper($code) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function defaultCurrency(): string
    {
        try {
            $code = Capsule::table('tblcurrencies')->where('default', 1)->value('code');
            return is_string($code) ? strtoupper($code) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private static function cartCount(string $capability): int
    {
        $items = $_SESSION['cart']['products'] ?? [];
        if (!is_array($items) || $items === []) {
            return 0;
        }
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && (int) ($item['pid'] ?? 0) > 0) {
                $ids[] = (int) $item['pid'];
            }
        }
        if ($ids === []) {
            return 0;
        }
        try {
            $types = [];
            foreach (Capsule::table('tblproducts')->whereIn('id', array_values(array_unique($ids)))->get(['id', 'servertype', 'configoption1']) as $row) {
                $types[(int) $row->id] = (string) $row->servertype === 'bladecp' ? strtolower(trim((string) $row->configoption1)) : '';
            }
        } catch (\Throwable) {
            return 0;
        }
        $count = 0;
        foreach ($ids as $id) {
            $count += ($types[$id] ?? '') === $capability ? 1 : 0;
        }
        return $count;
    }
}
