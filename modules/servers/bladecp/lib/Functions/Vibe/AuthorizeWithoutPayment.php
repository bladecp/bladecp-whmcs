<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Vibe;

use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\CommercialEntitlement;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Administrator button: deliver this paid Vibe service without payment.
 *
 * The exception is explicit and recorded with the administrator who made it.
 * It changes nothing remotely; the administrator runs Create afterwards.
 */
final class AuthorizeWithoutPayment
{
    public static function run(array $params): string
    {
        $adminId = self::adminId();
        if ($adminId === null) {
            return AdminText::t('entitlement.admin_required');
        }
        $serviceId = filter_var($params['serviceid'] ?? null, FILTER_VALIDATE_INT);
        if ($serviceId === false || $serviceId <= 0 || !CommercialEntitlement::authorize((int) $serviceId, $adminId)) {
            return AdminText::t('entitlement.authorize_failed');
        }
        return 'success';
    }

    /** The signed-in administrator allowed to view services and run module commands. */
    public static function adminId(): ?int
    {
        if (!class_exists(\WHMCS\Module\Addon\Bladecp\WhmcsSupportFlow::class)) {
            return null;
        }
        $admin = \WHMCS\Module\Addon\Bladecp\WhmcsSupportFlow::nativeAdmin();
        $id = is_array($admin) ? (int) ($admin['id'] ?? 0) : 0;
        return $id > 0 ? $id : null;
    }
}
