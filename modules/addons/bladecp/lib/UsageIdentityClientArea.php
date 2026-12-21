<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Bladecp;

use WHMCS\Module\Server\Bladecp\Api\Client;
use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Functions\Vibe\IdentityHandoff as ServerIdentityHandoff;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;
use WHMCS\Module\Server\Bladecp\Helpers\ServerConfig;
use WHMCS\Module\Server\Bladecp\Ui\Brand;
use WHMCS\Module\Server\Bladecp\Usage\CeilingReporter;
use WHMCS\Module\Server\Bladecp\Usage\ClientCredit;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Identity link of a GPU or AI service whose account waits for the customer
 * (`identity_link_required` at activation). Same Secure flow and callback as
 * Vibe; the session context tells the callback which flow it belongs to.
 */
final class UsageIdentityClientArea
{
    public const SESSION_KEY = 'bladecp_usage_identity_context';
    public const ROUTE = 'usage-identity';

    /** @param array<string,mixed> $vars @return array<string,mixed> */
    public static function render(array $vars): array
    {
        $post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
        $decision = IdentityHandoff::currentIdentityDecision();
        $identity = $decision['identity'];
        $clientId = is_array($identity) ? (int) ($identity['clientId'] ?? 0) : 0;
        $userId = is_array($identity) ? (int) ($identity['userId'] ?? 0) : 0;
        $isCallback = !$post && (string) ($_GET['action'] ?? '') === 'vibe-identity-callback';
        $error = '';
        $identityRedirect = '';
        $redirectTo = '';

        if ($isCallback) {
            self::noStore();
            $pending = $_SESSION[self::SESSION_KEY] ?? null;
            unset($_SESSION[self::SESSION_KEY]);
            $done = false;
            if (is_array($identity) && is_array($pending)
                && ($pending['route'] ?? '') === self::ROUTE
                && (int) ($pending['userId'] ?? 0) === $userId
                && (int) ($pending['clientId'] ?? 0) === $clientId
                && (int) ($pending['expiresAt'] ?? 0) >= time()) {
                $serviceId = (int) ($pending['serviceId'] ?? 0);
                $prepared = self::context($serviceId, $clientId);
                if ($prepared !== null) {
                    $handoff = ServerIdentityHandoff::complete($prepared['client'], $pending, $_GET);
                    if (($handoff['status'] ?? '') === 'ready' && self::finish($prepared, (string) $handoff['accountId'])) {
                        $redirectTo = self::panelUrl($serviceId);
                        $done = true;
                    }
                }
            }
            if (!$done) {
                $error = ClientText::get('usage_link_failed');
            }
        } elseif ($post && (string) ($_POST['bladecp_action'] ?? '') === 'usage_identity_start') {
            $serviceId = filter_var($_POST['serviceid'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $prepared = $clientId > 0 && $userId > 0 && self::validToken() ? self::context((int) $serviceId, $clientId) : null;
            if ($prepared === null) {
                $error = ClientText::get('usage_link_failed');
            } else {
                $context = [
                    'userId' => $userId,
                    'clientId' => $clientId,
                    'serviceId' => (int) $serviceId,
                    'usageCapability' => $prepared['capability'],
                    'usageCurrency' => $prepared['currency'],
                    'partnerAuthAt' => gmdate('c'),
                ];
                $handoff = ServerIdentityHandoff::begin($prepared['client'], $context);
                if (($handoff['status'] ?? '') === 'ready' && self::finish($prepared, (string) $handoff['accountId'])) {
                    $redirectTo = self::panelUrl((int) $serviceId);
                } elseif (($handoff['status'] ?? '') === 'link_required' && is_string($handoff['redirectTo'] ?? null)) {
                    $_SESSION[self::SESSION_KEY] = $context + ['route' => self::ROUTE, 'expiresAt' => time() + 600];
                    $identityRedirect = $handoff['redirectTo'];
                } else {
                    $error = ClientText::get('usage_link_failed');
                }
            }
        }

        $identityError = match ((string) ($decision['status'] ?? '')) {
            'ready' => '',
            'masquerading_admin' => ClientCopy::text('client-flows', 'activation_admin_blocked'),
            'not_owner' => ClientCopy::text('client-flows', 'activation_owner_only'),
            default => ClientCopy::text('client-flows', 'activation_sign_in'),
        };
        $serviceId = filter_var($_GET['serviceid'] ?? $_POST['serviceid'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        return [
            'pagetitle' => ClientText::get('usage_link_title'),
            'breadcrumb' => ['index.php?m=bladecp&action=usage-identity' => ClientText::get('usage_link_title')],
            'templatefile' => 'usage-identity',
            'requirelogin' => true,
            'forcessl' => true,
            'vars' => [
                'usageError' => $error !== '' ? $error : ($isCallback || $post ? '' : $identityError),
                'identityRedirect' => $identityRedirect,
                'redirectTo' => $redirectTo,
                'serviceId' => (int) $serviceId,
                'stripIdentityCallbackUrl' => $isCallback,
                'partnerBrandLogoHtml' => Brand::logo(32),
                'usageText' => [
                    'title' => ClientText::get('usage_link_title'),
                    'text' => ClientText::get('usage_link_text'),
                    'button' => ClientText::get('usage_link_button'),
                    'redirect' => ClientText::get('usage_link_redirect'),
                    'ready' => ClientText::get('usage_link_ready'),
                    'open' => ClientText::get('usage_open_panel'),
                ],
            ],
        ];
    }

    /**
     * Server-side context of a service waiting for the link: it must belong
     * to the signed-in client, be a GPU or AI product and still wait.
     *
     * @return array{serviceId:int,clientId:int,capability:string,currency:string,client:Client,params:array<string,mixed>}|null
     */
    public static function context(int $serviceId, int $clientId): ?array
    {
        if ($serviceId <= 0 || $clientId <= 0) {
            return null;
        }
        try {
            $service = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $serviceId)->where('userid', $clientId)->first();
            if ($service === null || !in_array(strtolower(trim((string) ($service->domainstatus ?? ''))), ['active', 'pending'], true)) {
                return null;
            }
            $product = \WHMCS\Database\Capsule::table('tblproducts')->where('id', (int) ($service->packageid ?? 0))->first();
            $capability = strtolower(trim((string) ($product->configoption1 ?? '')));
            if ($product === null || (string) ($product->servertype ?? '') !== 'bladecp' || !in_array($capability, UsageApi::CAPABILITIES, true)) {
                return null;
            }
            $local = UsageStore::service($serviceId);
            if (($local['state'] ?? '') !== UsageStore::PENDING_IDENTITY || trim((string) ($local['usage_account_uuid'] ?? '')) !== '') {
                return null;
            }
            $credit = ClientCredit::read($clientId);
            $params = ServerConfig::paramsForServerId((int) ($service->server ?? 0));
            if ($credit === null || $params === null || !in_array($credit['currency'], UsageApi::CURRENCIES, true)) {
                return null;
            }
            $params += [
                'serviceid' => $serviceId,
                'userid' => $clientId,
                'serverid' => (int) $service->server,
                'pid' => (int) $product->id,
                'configoption1' => $capability,
            ];
            return [
                'serviceId' => $serviceId,
                'clientId' => $clientId,
                'capability' => $capability,
                'currency' => $credit['currency'],
                'client' => Client::fromParams($params),
                'params' => $params,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Stores the linked account, confirmed by reading it back, and reports the credit. */
    public static function finish(array $prepared, string $usageAccountUuid): bool
    {
        try {
            $api = UsageService::api($prepared['params']);
            $view = UsageApi::view($api->account(strtolower($usageAccountUuid)));
            if ($view === null || !is_array($view['capabilities'][$prepared['capability']] ?? null)) {
                return false;
            }
            UsageService::remember($prepared['params'], $view, $prepared['capability']);
            CeilingReporter::reportClient((int) $prepared['clientId'], 'client_area');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function panelUrl(int $serviceId): string
    {
        return 'clientarea.php?action=productdetails&id=' . $serviceId;
    }

    private static function validToken(): bool
    {
        if (!function_exists('check_token')) {
            return false;
        }
        try {
            return check_token('WHMCS.default') !== false;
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
}
