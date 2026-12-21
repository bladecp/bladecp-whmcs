<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Vibe;

use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\CommercialEntitlement;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Administrator button: withdraw an authorization without payment. Access is
 * refused again from the next sign-in unless WHMCS shows a payment; the
 * service status is left to the administrator.
 */
final class RemovePaymentAuthorization
{
    public static function run(array $params): string
    {
        $adminId = AuthorizeWithoutPayment::adminId();
        if ($adminId === null) {
            return AdminText::t('entitlement.admin_required');
        }
        $serviceId = filter_var($params['serviceid'] ?? null, FILTER_VALIDATE_INT);
        if ($serviceId === false || $serviceId <= 0 || !CommercialEntitlement::revoke((int) $serviceId, $adminId)) {
            return AdminText::t('entitlement.authorize_failed');
        }
        return 'success';
    }
}
