<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Dedicated;

use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\DedicatedStatus;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Handles eligible Dedicated service reactivation. */
final class UnsuspendAccount
{
    public static function run(array $params): string
    {
        if (DedicatedStatus::refresh($params) === DedicatedStatus::PENDING_MANUAL) {
            return AdminText::t('dedicated.awaiting_unsuspend');
        }
        $result = \WHMCS\Module\Server\Bladecp\Functions\Stack\UnsuspendAccount::run($params);
        if ($result === 'success') {
            DedicatedStatus::remember($params, 'active');
        }
        return $result;
    }
}
