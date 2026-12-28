<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Stack;

use WHMCS\Module\Server\Bladecp\Api\Client;
use WHMCS\Module\Server\Bladecp\Api\Exceptions\ApiException;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\ProvisionLifecycle;
use WHMCS\Module\Server\Bladecp\Helpers\ServiceProperties;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** `_UnsuspendAccount` → POST /customer/provisions/:uuid/unsuspend. */
final class UnsuspendAccount
{
    public static function run(array $params): string
    {
        $uuid = ServiceProperties::provisionUuid($params);
        if ($uuid === null) {
            return 'BladeCP: provision UUID ausente.';
        }
        $client = Client::fromParams($params);
        $snapshot = ProvisionLifecycle::snapshot($client, $uuid);
        if ($snapshot === null) {
            Logger::logCall('UnsuspendAccount', ['uuid' => $uuid], ['error' => 'state_unavailable']);
            return AdminText::t('lifecycle.state_unavailable');
        }
        if (in_array($snapshot['status'], ProvisionLifecycle::ACTIVE, true)) {
            Logger::logCall('UnsuspendAccount', ['uuid' => $uuid], ['status' => $snapshot['status'], 'complete' => true]);
            return 'success';
        }

        try {
            $response = $client->post(
                "/provisions/{$uuid}/unsuspend",
                [],
                ['Idempotency-Key' => ProvisionLifecycle::key($params['serviceid'] ?? '0', 'unsuspend', $snapshot)]
            );
        } catch (ApiException $e) {
            // Trying again never works here: only BladeCP lifts its own suspension.
            if (($e->body['code'] ?? '') === 'suspended_by_bladecp') {
                Logger::logCall('UnsuspendAccount', ['uuid' => $uuid], ['error' => 'suspended_by_bladecp']);
                return AdminText::t('lifecycle.suspended_by_bladecp');
            }
            throw $e;
        }

        Logger::logCall('UnsuspendAccount', ['uuid' => $uuid], $response);
        if (!ProvisionLifecycle::confirms($response, $uuid, ProvisionLifecycle::ACTIVE)) {
            return AdminText::t('lifecycle.unsuspend_not_confirmed');
        }
        return 'success';
    }
}
