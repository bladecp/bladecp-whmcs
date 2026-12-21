<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Usage;

use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Admin button of the GPU product: hibernates every running machine of the account. */
final class HibernateAll
{
    public static function run(array $params): string
    {
        $serviceId = UsageService::serviceId($params);
        $uuid = UsageService::accountUuid($params);
        if ($uuid === null) {
            return AdminText::t('usage.error.usage_account_not_found');
        }
        $api = UsageService::api($params);
        try {
            $view = UsageApi::view($api->account($uuid));
            if ($view === null) {
                return AdminText::t('usage.error.state_unavailable');
            }
            $entry = UsageService::entryFor($view, 'gpu', $serviceId);
            if ($entry === null || !in_array($entry['status'], ['active', 'suspended'], true)) {
                return AdminText::t('usage.error.usage_account_terminated');
            }
            // Hibernating does not change the account version, so a key built
            // from it would replay the first answer for a day and leave the
            // machines started since then running. Each click is a new request;
            // repeating it only hibernates what is still running.
            $result = $api->hibernateAll($uuid, 'whmcs-' . $serviceId . '-hibernate-all-' . bin2hex(random_bytes(8)));
        } catch (\Throwable $error) {
            $code = UsageApi::errorCode($error);
            Logger::logCall('UsageHibernateAll', ['serviceId' => $serviceId], ['error' => $code !== '' ? $code : 'request_failed']);
            return Lifecycle::errorText($code !== '' ? $code : 'request_failed');
        }
        Logger::logCall('UsageHibernateAll', ['serviceId' => $serviceId], ['hibernating' => (int) ($result['hibernating'] ?? 0)]);
        return 'success';
    }
}
