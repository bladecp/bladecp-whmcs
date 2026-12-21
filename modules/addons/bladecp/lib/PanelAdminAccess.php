<?php
declare(strict_types=1);

namespace WHMCS\Module\Addon\Bladecp;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Api\Exceptions\ApiException;
use WHMCS\Module\Server\Bladecp\Api\Exceptions\RateLimitException;
use WHMCS\Module\Server\Bladecp\Functions\Vibe\IdentityHandoff;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\FederationConfig;
use WHMCS\Module\Server\Bladecp\Helpers\FederationLogout;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\ProductType;
use WHMCS\Module\Server\Bladecp\Helpers\ServerConfig;
use WHMCS\Module\Server\Bladecp\Helpers\ServiceProperties;
use WHMCS\Module\Server\Bladecp\Ui\Brand;

if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

/**
 * Opens the BladeCP Panel of a Stack or Edge service for the native WHMCS
 * administrator, with the partner's access to that service and without a
 * BladeCP account. This WHMCS installation signs the request.
 *
 * The admin area single sign-on only points to a fixed page of this WHMCS.
 * GET renders a POST back to it with the WHMCS CSRF token; only that POST
 * signs the assertion and asks BladeCP for a single-use code. The code leaves
 * this page in a POST body only, never in an address or a log.
 */
final class PanelAdminAccess
{
    public const ACTION = 'panel-admin-access';
    public const ASSERTION_HEADER = 'X-BladeCP-WHMCS-Admin-Assertion';
    public const HANDOFF_PATH = '/api/auth/partner-handoff';
    private const PRODUCT_TYPES = [ProductType::STACK_CONTAINER, ProductType::EDGE_CLOUD];
    private const PROVISION_FIELD = 'BladeCP Provision UUID';
    /** Tolerated difference between this server's clock and BladeCP's. */
    private const CLOCK_SKEW = 60;

    /**
     * Admin area single sign-on of a Stack or Edge service.
     *
     * @return array{success:bool,redirectTo?:string,errorMsg?:string}
     */
    public static function entry(array $params): array
    {
        $serviceId = self::positiveId($params['serviceid'] ?? null);
        if ($serviceId === null || self::uuid(ServiceProperties::provisionUuid($params)) === null) {
            return ['success' => false, 'errorMsg' => AdminText::t('panel_access.service_invalid')];
        }
        $url = self::entryUrl($serviceId);
        if ($url === null) {
            return ['success' => false, 'errorMsg' => AdminText::t('panel_access.system_url')];
        }
        return ['success' => true, 'redirectTo' => $url];
    }

    /** Derived from the WHMCS System URL only, never from the browser. */
    public static function entryUrl(int $serviceId): ?string
    {
        $callback = $serviceId > 0 ? IdentityHandoff::callbackUrl() : null;
        if ($callback === null) {
            return null;
        }
        return str_replace('action=vibe-identity-callback', 'action=' . self::ACTION, $callback) . '&serviceid=' . $serviceId;
    }

    /** Public client area page, authorized by the native administrator session only. */
    public static function render(): array
    {
        self::noStore();
        $serviceId = self::positiveId($_POST['serviceid'] ?? $_GET['serviceid'] ?? null);
        if ($serviceId === null) {
            return self::page(['panelError' => AdminText::t('panel_access.service_invalid')]);
        }
        $admin = WhmcsSupportFlow::nativeAdmin();
        if ($admin === null) {
            return self::page(['panelError' => AdminText::t('panel_access.denied')]);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return self::page(['autoSubmit' => true, 'serviceId' => $serviceId]);
        }
        if (!self::csrfValid()) {
            return self::page(['panelError' => AdminText::t('panel_access.expired')]);
        }
        $result = self::issue($serviceId, $admin);
        if (($result['ok'] ?? false) !== true) {
            return self::page(['panelError' => (string) ($result['error'] ?? AdminText::t('panel_access.unavailable'))]);
        }
        return self::page(['panelUrl' => $result['url'], 'panelCode' => $result['code']]);
    }

    /** Last resort of the route when anything above failed unexpectedly. */
    public static function failurePage(): array
    {
        return self::page(['panelError' => AdminText::t('panel_access.unavailable')]);
    }

    /**
     * Signs the assertion and asks BladeCP for the single-use Panel code.
     *
     * @param array{id:int,name:string} $admin
     * @return array{ok:true,url:string,code:string,expiresAt:string}|array{ok:false,error:string}
     */
    public static function issue(int $serviceId, array $admin): array
    {
        $context = self::serviceContext($serviceId);
        if ($context === null) {
            return self::failure('service_context', 'panel_access.service_invalid');
        }
        $config = FederationConfig::forServer($context['serverId']);
        if ($config === null || ($config['enabled'] ?? false) !== true || self::uuid($config['installationId'] ?? null) === null) {
            return self::failure('federation_config', 'panel_access.federation_off');
        }
        $phase = 'server_client';
        try {
            $client = ServerConfig::clientForServerId($context['serverId']);
            if ($client === null) {
                return self::failure($phase, 'panel_access.unavailable');
            }
            $phase = 'track_session';
            // The same session record as the Vibe support access: an admin
            // logout revokes this fingerprint at BladeCP through the cron.
            $fingerprint = FederationConfig::supportSessionFingerprint();
            FederationLogout::trackSupport($context['serverId'], $admin['id'], (string) $config['installationId'], $fingerprint);
            $phase = 'sign_assertion';
            $assertion = FederationConfig::panelAccessAssertion($context['serverId'], self::claims($context, $admin, $fingerprint));
            $phase = 'panel_access_api';
            $response = $client->post(
                '/provisions/' . rawurlencode($context['provisionUuid']) . '/panel-access',
                ['installationId' => (string) $config['installationId']],
                [self::ASSERTION_HEADER => $assertion]
            );
            unset($assertion);
            $handoff = self::handoff($response);
            if ($handoff === null) {
                return self::failure('response_contract', 'panel_access.unavailable');
            }
            Logger::logCall('PanelAdminAccess', ['serviceId' => $context['serviceId'], 'provisionUuid' => $context['provisionUuid']],
                ['url' => $handoff['url'], 'expiresAt' => $handoff['expiresAt']]);
            return ['ok' => true] + $handoff;
        } catch (ApiException $error) {
            return self::failure($phase, self::apiErrorKey($error), $error);
        } catch (\Throwable $error) {
            return self::failure($phase, $phase === 'track_session' ? 'panel_access.session_closed' : 'panel_access.unavailable', $error);
        }
    }

    /**
     * The admin identity of the Vibe support assertion, the WHMCS service and
     * the BladeCP provision it opens.
     *
     * @param array{serviceId:int,clientId:int,provisionUuid:string} $context
     * @param array{id:int,name:string} $admin
     * @return array<string,string>
     */
    public static function claims(array $context, array $admin, string $fingerprint): array
    {
        return [
            'sessionFingerprint' => $fingerprint,
            'externalAdminSubject' => 'whmcs-admin:' . $admin['id'],
            'operatorName' => $admin['name'],
            'externalClientAccountId' => 'whmcs-client:' . $context['clientId'],
            'externalServiceId' => (string) $context['serviceId'],
            'accessKind' => 'native_admin',
            'provisionUuid' => $context['provisionUuid'],
        ];
    }

    /**
     * Accepts only the documented answer: an HTTPS Panel handoff address, an
     * opaque code and an expiry that has not passed.
     *
     * @return array{url:string,code:string,expiresAt:string}|null
     */
    public static function handoff(mixed $response): ?array
    {
        if (!is_array($response)) {
            return null;
        }
        $url = $response['url'] ?? null;
        $code = $response['code'] ?? null;
        $expiresAt = $response['expiresAt'] ?? null;
        if (!is_string($url) || !is_string($code) || !is_string($expiresAt)
            || !self::isHandoffUrl($url) || preg_match('/^[A-Za-z0-9_-]{32,512}$/D', $code) !== 1) {
            return null;
        }
        $expires = strtotime($expiresAt);
        if ($expires === false || $expires <= time() - self::CLOCK_SKEW) {
            return null;
        }
        return ['url' => $url, 'code' => $code, 'expiresAt' => $expiresAt];
    }

    public static function isHandoffUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F"\'<>\\\\`]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && (string) ($parts['host'] ?? '') !== ''
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            && ($parts['path'] ?? '') === self::HANDOFF_PATH;
    }

    /** @return array{serviceId:int,serverId:int,clientId:int,provisionUuid:string}|null */
    private static function serviceContext(int $serviceId): ?array
    {
        try {
            $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
            if ($service === null) {
                return null;
            }
            $serverId = self::positiveId($service->server ?? null);
            $productId = self::positiveId($service->packageid ?? null);
            $clientId = self::positiveId($service->userid ?? null);
            if ($serverId === null || $productId === null || $clientId === null) {
                return null;
            }
            $product = Capsule::table('tblproducts')->where('id', $productId)->first();
            if ($product === null
                || strtolower(trim((string) ($product->servertype ?? ''))) !== 'bladecp'
                || !in_array(strtolower(trim((string) ($product->configoption1 ?? ''))), self::PRODUCT_TYPES, true)) {
                return null;
            }
            $uuid = self::uuid(self::adminOnlyField($serviceId, $productId, self::PROVISION_FIELD));
            return $uuid === null ? null : ['serviceId' => $serviceId, 'serverId' => $serverId, 'clientId' => $clientId, 'provisionUuid' => $uuid];
        } catch (\Throwable) {
            return null;
        }
    }

    /** A field the customer can edit never selects the provision to open. */
    private static function adminOnlyField(int $serviceId, int $productId, string $name): ?string
    {
        $field = Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->where('fieldname', $name)->first();
        if ($field === null || empty($field->adminonly)) {
            return null;
        }
        $row = Capsule::table('tblcustomfieldsvalues')->where('fieldid', (int) ($field->id ?? 0))->where('relid', $serviceId)->first();
        $value = trim((string) ($row->value ?? ''));
        return $value === '' ? null : $value;
    }

    private static function apiErrorKey(ApiException $error): string
    {
        $body = is_array($error->body) ? $error->body : [];
        $code = strtolower(trim((string) ($body['code'] ?? $body['error']['code'] ?? '')));
        if (in_array($code, ['invalid_federation_proof', 'federation_unavailable', 'invalid_whmcs_admin_assertion'], true)) {
            return 'panel_access.proof_rejected';
        }
        return match (true) {
            $error instanceof RateLimitException, $error->httpStatus === 429 => 'panel_access.rate_limited',
            $error->httpStatus === 401 => 'panel_access.credential',
            $error->httpStatus === 403 => 'panel_access.proof_rejected',
            $error->httpStatus === 404 => 'panel_access.not_found',
            $error->httpStatus === 409, $error->httpStatus === 422 => 'panel_access.conflict',
            default => 'panel_access.unavailable',
        };
    }

    /**
     * Logs a bounded stage, the exception class and the HTTP status only:
     * never the assertion, the code, the session or an exception message.
     *
     * @return array{ok:false,error:string}
     */
    private static function failure(string $stage, string $messageKey, ?\Throwable $error = null): array
    {
        $status = $error instanceof ApiException ? $error->httpStatus : 0;
        try {
            Logger::logCall('PanelAdminAccess', ['stage' => $stage], [
                'error' => $stage . ':' . $messageKey,
                'httpStatus' => $status,
                'exceptionClass' => $error === null ? '' : get_class($error),
            ]);
        } catch (\Throwable) {
        }
        if (function_exists('logActivity')) {
            try { logActivity('BladeCP Panel Admin SSO: stage=' . $stage . ' reason=' . $messageKey . ($status > 0 ? ' http=' . $status : '')); } catch (\Throwable) { }
        }
        return ['ok' => false, 'error' => AdminText::t($messageKey)];
    }

    /** @param array<string,mixed> $vars */
    private static function page(array $vars): array
    {
        return [
            'pagetitle' => AdminText::t('panel_access.page_title'),
            'templatefile' => 'panel-admin-access',
            // The native administrator session authorizes this page. A
            // customer login would defeat the purpose of the admin button.
            'requirelogin' => false,
            'forcessl' => true,
            'vars' => $vars + [
                'panelError' => '',
                'autoSubmit' => false,
                'serviceId' => 0,
                'panelUrl' => '',
                'panelCode' => '',
                'panelFormUrl' => 'index.php?m=bladecp&action=' . self::ACTION,
                'panelLogoHtml' => Brand::logo(28),
                'panelText' => self::text(),
            ],
        ];
    }

    /** @return array<string,string> */
    private static function text(): array
    {
        $text = [];
        foreach (['preparing_title', 'preparing_text', 'opening_title', 'opening_text', 'continue', 'failed_title', 'close_tab', 'no_script'] as $key) {
            $text[$key] = AdminText::t('panel_access.' . $key);
        }
        return $text;
    }

    private static function csrfValid(): bool
    {
        try {
            return function_exists('check_token') && check_token('WHMCS.default') !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function noStore(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, max-age=0');
            header('Pragma: no-cache');
            header('Referrer-Policy: no-referrer');
        }
    }

    private static function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        return is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 ? (int) $value : null;
    }

    private static function uuid(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1 ? $value : null;
    }
}
