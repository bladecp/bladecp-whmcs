<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Usage;

use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\VibeServiceOperationLock;
use WHMCS\Module\Server\Bladecp\Usage\CeilingReporter;
use WHMCS\Module\Server\Bladecp\Usage\ClientCredit;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Opens the customer's usage account, or enables this product's capability
 * on the live account of the same WHMCS Client Account. No machine and no
 * key are created here: the customer does that in the panel.
 *
 * Without a proven identity the API answers `identity_link_required`: the
 * service is kept as waiting for the customer, who links the account from
 * the client area (same identity link as Vibe).
 */
final class CreateAccount
{
    public static function run(array $params): string
    {
        $serviceId = UsageService::serviceId($params);
        if ($serviceId <= 0) {
            return AdminText::t('usage.error.service_missing');
        }
        $release = VibeServiceOperationLock::acquire($serviceId);
        if ($release === null) {
            return AdminText::t('usage.error.busy');
        }
        try {
            return self::execute($params, $serviceId);
        } finally {
            $release();
        }
    }

    private static function execute(array $params, int $serviceId): string
    {
        $capability = UsageService::capability($params);
        $clientId = UsageService::clientId($params);
        $serverId = UsageService::serverId($params);
        if ($clientId <= 0 || $serverId <= 0) {
            return AdminText::t('usage.error.service_missing');
        }
        $api = UsageService::api($params);

        $uuid = UsageService::accountUuid($params);
        if ($uuid !== null) {
            try {
                $view = UsageApi::view($api->account($uuid));
                $entry = $view === null ? null : UsageService::entryFor($view, $capability, $serviceId);
                if ($entry !== null && in_array($entry['status'], ['active', 'suspended'], true)) {
                    UsageService::remember($params, $view, $capability);
                    return 'success';
                }
                // A closed service is never reopened by a new create: BladeCP
                // would answer with the closed capability (or a replay of the
                // first answer) and WHMCS would show it active.
                if ($view !== null && ($entry === null || in_array($entry['status'], ['terminating', 'terminated'], true))
                    && UsageStore::service($serviceId) !== null) {
                    UsageStore::setServiceState($serviceId, $entry === null ? 'terminated' : $entry['status']);
                    return Lifecycle::errorText('usage_account_terminated');
                }
            } catch (\Throwable) {
                // Falls through to the idempotent create, which answers with
                // the account of this service when it already exists.
            }
        }

        $credit = ClientCredit::read($clientId);
        if ($credit === null) {
            return AdminText::t('usage.error.client_unreadable');
        }
        if (!in_array($credit['currency'], UsageApi::CURRENCIES, true)) {
            return AdminText::t('usage.error.currency_not_allowed');
        }
        if (!ClientCredit::addFundsSettings()['enabled']) {
            return AdminText::t('usage.error.add_funds_disabled');
        }
        if (UsageStore::liveCapabilityService($clientId, $capability, $serviceId) !== null) {
            return AdminText::t('usage.error.capability_already_active');
        }
        $userId = UsageService::ownerUserId($clientId);
        if ($userId === null) {
            return AdminText::t('usage.error.owner_missing');
        }

        try {
            $response = $api->createAccount([
                'externalServiceId' => (string) $serviceId,
                'capability' => $capability,
                'currency' => $credit['currency'],
                'externalUserSubject' => 'whmcs-user:' . $userId,
                'externalClientAccountId' => 'whmcs-client:' . $clientId,
            ], 'whmcs-' . $serviceId . '-create');
        } catch (\Throwable $error) {
            return self::failure($error, $params, $serviceId, $clientId, $serverId, $capability);
        }
        $view = UsageApi::view($response);
        if ($view === null || UsageService::entryFor($view, $capability, $serviceId) === null) {
            Logger::logCall('UsageCreateAccount', ['serviceId' => $serviceId, 'capability' => $capability], ['error' => 'response_contract']);
            return AdminText::t('usage.error.response_contract');
        }
        UsageService::remember($params, $view, $capability);
        Logger::logCall('UsageCreateAccount', ['serviceId' => $serviceId, 'capability' => $capability], [
            'usageAccountUuid' => $view['uuid'], 'status' => $view['status'],
        ]);
        // First ceiling: without it BladeCP admits nothing new (`unknown`).
        try {
            $account = UsageStore::account($view['uuid']);
            if ($account !== null) {
                CeilingReporter::send($serverId, [$account], 'admin', microtime(true) + 8);
            }
        } catch (\Throwable) {
            // The module cron reports within a minute.
        }
        return 'success';
    }

    private static function failure(\Throwable $error, array $params, int $serviceId, int $clientId, int $serverId, string $capability): string
    {
        $code = UsageApi::errorCode($error);
        Logger::logCall('UsageCreateAccount', ['serviceId' => $serviceId, 'capability' => $capability], [
            'error' => $code !== '' ? $code : 'request_failed', 'httpStatus' => UsageApi::httpStatus($error),
        ]);
        if ($code === 'identity_link_required') {
            // Free activation: the service is delivered and waits for the
            // customer to link the BladeCP identity in the client area.
            UsageStore::saveService($serviceId, $clientId, $serverId, $capability, null, UsageStore::PENDING_IDENTITY, $code);
            return 'success';
        }
        if (in_array($code, ['identity_binding_conflict', 'commercial_context_conflict', 'service_account_conflict'], true)) {
            UsageStore::saveService($serviceId, $clientId, $serverId, $capability, null, 'review', $code);
        }
        return Lifecycle::errorText($code);
    }
}
