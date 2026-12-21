<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Usage;

use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\VibeServiceOperationLock;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Suspend, reactivate and terminate one capability of a usage account.
 *
 * Same pattern as Vibe: read the account first; a capability already in the
 * target state completes without a call; otherwise the idempotency key
 * carries the resource version read, so suspend, reactivate and suspend
 * again on the same day reach BladeCP every time.
 */
final class Lifecycle
{
    private const TARGETS = [
        'suspend' => ['suspended'],
        'reactivate' => ['active'],
        'terminate' => ['terminating', 'terminated'],
    ];

    public static function run(array $params, string $operation): string
    {
        $serviceId = UsageService::serviceId($params);
        if ($serviceId <= 0 || !isset(self::TARGETS[$operation])) {
            return AdminText::t('usage.error.service_missing');
        }
        $release = VibeServiceOperationLock::acquire($serviceId);
        if ($release === null) {
            return AdminText::t('usage.error.busy');
        }
        try {
            return self::execute($params, $serviceId, $operation);
        } finally {
            $release();
        }
    }

    private static function execute(array $params, int $serviceId, string $operation): string
    {
        $capability = UsageService::capability($params);
        $targets = self::TARGETS[$operation];
        $uuid = UsageService::accountUuid($params);
        $local = UsageStore::service($serviceId);
        if ($uuid === null) {
            // Never linked: there is nothing at BladeCP. Keep the local state
            // so a later identity link starts from the right place.
            if ($local !== null) {
                UsageStore::setServiceState($serviceId, match ($operation) {
                    'suspend' => 'suspended',
                    'reactivate' => UsageStore::PENDING_IDENTITY,
                    default => 'terminated',
                });
            }
            return 'success';
        }
        $api = UsageService::api($params);
        try {
            $view = UsageApi::view($api->account($uuid));
        } catch (\Throwable $error) {
            $code = UsageApi::errorCode($error);
            if ($code === 'usage_account_not_found' && $operation === 'terminate') {
                UsageStore::setServiceState($serviceId, 'terminated');
                return 'success';
            }
            return self::errorText($code !== '' ? $code : 'state_unavailable');
        }
        if ($view === null) {
            return self::errorText('state_unavailable');
        }
        // Only this service's own capability: when the account shows another
        // service for it, this one is already closed and the live one belongs
        // to a different WHMCS service that must not be touched.
        $entry = UsageService::entryFor($view, $capability, $serviceId);
        $current = is_array($entry) ? $entry['status'] : 'terminated';
        if (in_array($current, $targets, true) || ($operation === 'terminate' && $entry === null)) {
            UsageService::remember($params, $view, $capability);
            if ($entry === null) {
                UsageStore::setServiceState($serviceId, 'terminated');
            }
            return 'success';
        }
        if ($entry === null || $current === 'terminated') {
            UsageStore::setServiceState($serviceId, 'terminated');
            return self::errorText('usage_account_terminated');
        }

        $key = 'whmcs-' . $serviceId . '-' . $operation . '-' . $view['resourceVersion'];
        try {
            $response = match ($operation) {
                'suspend' => $api->suspend($uuid, $capability, self::reason($params), $key),
                'reactivate' => $api->reactivate($uuid, $capability, $key),
                default => $api->terminate($uuid, $capability, $key),
            };
        } catch (\Throwable $error) {
            $code = UsageApi::errorCode($error);
            Logger::logCall('Usage' . ucfirst($operation), ['serviceId' => $serviceId, 'usageAccountUuid' => $uuid], ['error' => $code !== '' ? $code : 'request_failed']);
            if ($code === 'usage_account_terminated' && $operation === 'terminate') {
                UsageStore::setServiceState($serviceId, 'terminated');
                return 'success';
            }
            return self::errorText($code !== '' ? $code : 'request_failed');
        }
        $after = UsageApi::view($response);
        $status = $after === null ? null : (UsageService::entryFor($after, $capability, $serviceId)['status'] ?? null);
        if ($after === null || !in_array($status, $targets, true)) {
            Logger::logCall('Usage' . ucfirst($operation), ['serviceId' => $serviceId, 'usageAccountUuid' => $uuid], ['error' => 'not_confirmed']);
            return AdminText::t('usage.error.not_confirmed');
        }
        UsageService::remember($params, $after, $capability);
        Logger::logCall('Usage' . ucfirst($operation), ['serviceId' => $serviceId, 'usageAccountUuid' => $uuid], ['status' => $status]);
        return 'success';
    }

    /** WHMCS suspension reason to the contract reasons. */
    private static function reason(array $params): string
    {
        $text = strtolower(trim((string) ($params['suspendreason'] ?? '')));
        if ($text === '') {
            return 'partner_request';
        }
        if (str_contains($text, 'overdue') || str_contains($text, 'payment') || str_contains($text, 'pagamento')) {
            return 'non_payment';
        }
        if (str_contains($text, 'abuse') || str_contains($text, 'abuso')) {
            return 'abuse';
        }
        return 'other';
    }

    /** Administrator message for an API error code. */
    public static function errorText(string $code): string
    {
        $key = 'usage.error.' . $code;
        $text = AdminText::t($key);
        return $text === $key ? AdminText::t('usage.error.generic', ['code' => $code === '' ? 'request_failed' : $code]) : $text;
    }
}
