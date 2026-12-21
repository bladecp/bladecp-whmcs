<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Usage;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Reactivates this product's capability of the usage account. */
final class UnsuspendAccount
{
    public static function run(array $params): string
    {
        return Lifecycle::run($params, 'reactivate');
    }
}
