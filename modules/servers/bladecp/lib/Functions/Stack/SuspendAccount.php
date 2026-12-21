<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Stack;

use WHMCS\Module\Server\Bladecp\Api\Client;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\ProvisionLifecycle;
use WHMCS\Module\Server\Bladecp\Helpers\ServiceProperties;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Suspends a provision by UUID, confirming the resulting state. */
final class SuspendAccount
{
    public static function run(array $params): string
    {
        $uuid = ServiceProperties::provisionUuid($params);
        if ($uuid === null) {
            return 'BladeCP: provision UUID ausente — serviço não foi criado pelo módulo?';
        }
        $client = Client::fromParams($params);
        $snapshot = ProvisionLifecycle::snapshot($client, $uuid);
        if ($snapshot === null) {
            Logger::logCall('SuspendAccount', ['uuid' => $uuid], ['error' => 'state_unavailable']);
            return AdminText::t('lifecycle.state_unavailable');
        }
        if (in_array($snapshot['status'], ProvisionLifecycle::SUSPENDED, true)) {
            Logger::logCall('SuspendAccount', ['uuid' => $uuid], ['status' => $snapshot['status'], 'complete' => true]);
            return 'success';
        }

        $response = $client->post(
            "/provisions/{$uuid}/suspend",
            ['reason' => 'admin-suspend'],
            ['Idempotency-Key' => ProvisionLifecycle::key($params['serviceid'] ?? '0', 'suspend', $snapshot)]
        );

        Logger::logCall('SuspendAccount', ['uuid' => $uuid], $response);
        if (!ProvisionLifecycle::confirms($response, $uuid, ProvisionLifecycle::SUSPENDED)) {
            return AdminText::t('lifecycle.suspend_not_confirmed');
        }
        return 'success';
    }
}
