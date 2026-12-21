<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Dedicated;

use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\DedicatedStatus;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Handles eligible Dedicated service termination. */
final class TerminateAccount
{
    public static function run(array $params): string
    {
        if (DedicatedStatus::refresh($params) === DedicatedStatus::PENDING_MANUAL) {
            return AdminText::t('dedicated.awaiting_terminate');
        }
        return \WHMCS\Module\Server\Bladecp\Functions\Stack\TerminateAccount::run($params);
    }
}
