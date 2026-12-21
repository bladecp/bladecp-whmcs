<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * "Open panel": a short, single-use link to the partner-branded panel, on
 * the GPU or the AI area. The link never signs anyone in by itself: the
 * customer's own BladeCP session is required.
 */
final class ServiceSingleSignOn
{
    public static function run(array $params): array
    {
        $serviceId = UsageService::serviceId($params);
        $capability = UsageService::capability($params);
        $uuid = UsageService::accountUuid($params);
        if ($uuid === null) {
            $local = UsageStore::service($serviceId);
            if (($local['state'] ?? '') === UsageStore::PENDING_IDENTITY) {
                return ['success' => true, 'redirectTo' => self::identityUrl($serviceId)];
            }
            return ['success' => false, 'errorMsg' => ClientText::get('sso_usage_unavailable', [], null, $params)];
        }
        if (!self::serviceActive($serviceId)) {
            return ['success' => false, 'errorMsg' => ClientText::get('sso_usage_unavailable', [], null, $params)];
        }
        try {
            $url = UsageService::api($params)->ssoLink($uuid, $capability, 300);
        } catch (\Throwable $error) {
            Logger::logCall('UsageSingleSignOn', ['serviceId' => $serviceId], ['error' => \WHMCS\Module\Server\Bladecp\Api\UsageApi::errorCode($error) ?: 'request_failed']);
            $url = null;
        }
        if ($url === null) {
            return ['success' => false, 'errorMsg' => ClientText::get('sso_usage_unavailable', [], null, $params)];
        }
        // The link is a one-time credential: never logged.
        return ['success' => true, 'redirectTo' => $url];
    }

    public static function identityUrl(int $serviceId): string
    {
        $base = '';
        try {
            if (class_exists(\WHMCS\Config\Setting::class)) {
                $base = trim((string) \WHMCS\Config\Setting::getValue('SystemURL'));
            }
        } catch (\Throwable) {
        }
        $base = $base === '' ? trim((string) ($GLOBALS['CONFIG']['SystemURL'] ?? '')) : $base;
        return ($base === '' ? '' : rtrim($base, '/') . '/') . 'index.php?m=bladecp&action=usage-identity&serviceid=' . $serviceId;
    }

    private static function serviceActive(int $serviceId): bool
    {
        try {
            $status = Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus');
            return in_array(strtolower(trim((string) $status)), ['active', 'suspended'], true);
        } catch (\Throwable) {
            return false;
        }
    }
}
