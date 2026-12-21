<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Stack;

use WHMCS\Module\Server\Bladecp\Api\Client;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\ParamsMapper;
use WHMCS\Module\Server\Bladecp\Helpers\ServiceProperties;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Creates a short-lived SSO link for a provision. */
final class ServiceSingleSignOn
{
    public static function run(array $params): array
    {
        // The admin area button opens the Panel with the partner's access to
        // this service, signed by this WHMCS. The client area keeps the
        // customer's own sign-in link below.
        if (self::isAdminAreaRequest(defined('ADMINAREA'), defined('CLIENTAREA'), self::adminSession())) {
            return class_exists(\WHMCS\Module\Addon\Bladecp\PanelAdminAccess::class)
                ? \WHMCS\Module\Addon\Bladecp\PanelAdminAccess::entry($params)
                : ['success' => false, 'errorMsg' => AdminText::t('panel_access.addon_required')];
        }

        $uuid = ServiceProperties::provisionUuid($params);
        if ($uuid === null) {
            return ['success' => false, 'errorMsg' => ClientText::get('sso_provision_missing', [], null, $params)];
        }
        try {
            $client = Client::fromParams($params);
            $response = $client->post("/provisions/{$uuid}/sso-link", [
                'ttl_seconds' => 300,
                'target' => 'panel',
            ]);
            Logger::logCall('ServiceSingleSignOn', ['uuid' => $uuid], $response);
            $url = $response['url'] ?? null;
            if (!ParamsMapper::isAbsoluteHttpsUrl($url)) {
                return [
                    'success' => false,
                    'errorMsg' => ClientText::get('sso_panel_link_invalid', [], null, $params),
                ];
            }
            return [
                'success' => true,
                'redirectTo' => $url,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'errorMsg' => $e->getMessage()];
        }
    }

    /**
     * An administrator signed in to WHMCS who opens the client area, for
     * example after Login as Owner, still uses the client flow there.
     */
    public static function isAdminAreaRequest(bool $adminArea, bool $clientArea, bool $adminSession): bool
    {
        return $adminSession && ($adminArea || !$clientArea);
    }

    private static function adminSession(): bool
    {
        try {
            if (!class_exists(\WHMCS\Authentication\CurrentUser::class)) {
                return false;
            }
            $current = new \WHMCS\Authentication\CurrentUser();
            return method_exists($current, 'isAuthenticatedAdmin') && $current->isAuthenticatedAdmin() === true;
        } catch (\Throwable) {
            return false;
        }
    }
}
