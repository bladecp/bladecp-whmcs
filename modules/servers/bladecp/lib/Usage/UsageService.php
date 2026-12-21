<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Api\Client;
use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\ProductType;
use WHMCS\Module\Server\Bladecp\Helpers\ServiceProperties;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** WHMCS service context of a GPU or AI product. */
final class UsageService
{
    /** Optional product custom field mirroring the account, for the admin. */
    public const FIELD = 'BladeCP Usage Account UUID';

    /** @var (callable(array<string,mixed>):UsageApi)|null tests replace the API */
    public static $apiFactory = null;

    /** @param array<string,mixed> $params */
    public static function capability(array $params): string
    {
        $type = ProductType::getFromParams($params);
        if (!ProductType::isUsage($type)) {
            throw new \RuntimeException('BladeCP: this product is not a GPU or AI product.');
        }
        return $type;
    }

    /** @param array<string,mixed> $params */
    public static function serviceId(array $params): int
    {
        return max(0, (int) ($params['serviceid'] ?? 0));
    }

    /** @param array<string,mixed> $params */
    public static function clientId(array $params): int
    {
        $id = (int) ($params['userid'] ?? 0);
        if ($id <= 0 && is_array($params['clientsdetails'] ?? null)) {
            $id = (int) ($params['clientsdetails']['userid'] ?? $params['clientsdetails']['id'] ?? 0);
        }
        if ($id <= 0 && self::serviceId($params) > 0) {
            try {
                $id = (int) Capsule::table('tblhosting')->where('id', self::serviceId($params))->value('userid');
            } catch (\Throwable) {
                $id = 0;
            }
        }
        return max(0, $id);
    }

    /** @param array<string,mixed> $params */
    public static function serverId(array $params): int
    {
        $id = (int) ($params['serverid'] ?? 0);
        if ($id <= 0 && self::serviceId($params) > 0) {
            try {
                $id = (int) Capsule::table('tblhosting')->where('id', self::serviceId($params))->value('server');
            } catch (\Throwable) {
                $id = 0;
            }
        }
        return max(0, $id);
    }

    /** @param array<string,mixed> $params */
    public static function api(array $params): UsageApi
    {
        if (is_callable(self::$apiFactory)) {
            return (self::$apiFactory)($params);
        }
        return new UsageApi(Client::fromParams($params));
    }

    /** @param array<string,mixed> $params */
    public static function accountUuid(array $params): ?string
    {
        $row = UsageStore::service(self::serviceId($params));
        $uuid = is_array($row) ? trim((string) ($row['usage_account_uuid'] ?? '')) : '';
        if ($uuid === '') {
            $field = ServiceProperties::get($params, self::FIELD);
            $uuid = is_string($field) ? strtolower(trim($field)) : '';
        }
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) === 1 ? $uuid : null;
    }

    /**
     * The WHMCS user that owns the client account: the identity the usage
     * account is bound to. Resolved on the server, never from the browser.
     */
    public static function ownerUserId(int $clientId): ?int
    {
        if ($clientId <= 0) {
            return null;
        }
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable('tblusers_clients')) {
                return null;
            }
            $id = Capsule::table('tblusers_clients')->where('client_id', $clientId)->where('owner', 1)->value('auth_user_id');
            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Stores the account of a service and its local state.
     *
     * @param array<string,mixed> $params
     * @param array{uuid:string,currency:string,capabilities:array<string,mixed>} $view
     */
    public static function remember(array $params, array $view, string $capability): string
    {
        $entry = self::entryFor($view, $capability, self::serviceId($params));
        $state = is_array($entry) ? self::localState((string) $entry['status']) : 'review';
        $serviceId = self::serviceId($params);
        $clientId = self::clientId($params);
        $serverId = self::serverId($params);
        UsageStore::saveAccount($view['uuid'], $clientId, $serverId, $view['currency']);
        UsageStore::saveService($serviceId, $clientId, $serverId, $capability, $view['uuid'], $state);
        try {
            ServiceProperties::save($params, [self::FIELD => $view['uuid']]);
        } catch (\Throwable) {
            // The optional custom field never blocks the lifecycle.
        }
        return $state;
    }

    /**
     * The capability of the account as this WHMCS service holds it. The
     * account shows one service per capability: the live one, else the
     * latest. When it names another service, this one is no longer live
     * there (only one service per capability lives at a time), so the
     * answer is `null` and nothing may act on that capability for it.
     *
     * @param array{capabilities:array<string,?array{status:string,externalServiceId:string,resourceVersion:int}>} $view
     * @return array{status:string,externalServiceId:string,resourceVersion:int}|null
     */
    public static function entryFor(array $view, string $capability, int $serviceId): ?array
    {
        $entry = $view['capabilities'][$capability] ?? null;
        if (!is_array($entry) || $serviceId <= 0) {
            return null;
        }
        return $entry['externalServiceId'] === (string) $serviceId ? $entry : null;
    }

    public static function localState(string $remote): string
    {
        return match (strtolower($remote)) {
            'active' => 'active',
            'suspended' => 'suspended',
            'terminating' => 'terminating',
            'terminated' => 'terminated',
            default => 'review',
        };
    }
}
