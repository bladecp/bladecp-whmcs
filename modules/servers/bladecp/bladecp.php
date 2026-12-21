<?php

/**
 * BladeCP — WHMCS Provisioning Module (entrypoint).
 *
 * Thin global functions delegating to ProductTypeRouter. The
 * `BladeCP Product Type` ConfigOption selects the matching Functions namespace.
 * Vibe uses its dedicated account lifecycle and never falls back to infrastructure.
 *
 * Native WHMCS autoload (no Composer, no vendor/) over `lib/`.
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require __DIR__ . '/moduleVersion.php';
require_once __DIR__ . '/bootstrap.php';

\WHMCS\Module\Server\Bladecp\Bootstrap::registerServerAutoloader(__DIR__);

use WHMCS\Module\Server\Bladecp\Config\ConfigOptions;
use WHMCS\Module\Server\Bladecp\Config\MetaData;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Router\ProductTypeRouter;

/**
 * Every global is the same 3 lines: delegate to the router, catch
 * Throwable, log + return the WHMCS-contract error string. WHMCS calls
 * these by reflection so they stay untyped at the boundary.
 */
function bladecp_dispatch(string $function, array $params)
{
    try {
        return ProductTypeRouter::dispatch($function, $params);
    } catch (\Throwable $e) {
        Logger::logCall($function, $params, [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
        return $e->getMessage();
    }
}

function bladecp_MetaData(): array
{
    return MetaData::build();
}

function bladecp_ConfigOptions(array $params = []): array
{
    return ConfigOptions::build($params);
}

/**
 * Aba branded "Configuração & Status" no admin do serviço — UI
 * própria do módulo (sem addon, renderização nativa do WHMCS).
 * Fail-soft: qualquer erro → aba some, nunca quebra a tela admin.
 */
function bladecp_AdminServicesTabFields(array $params): array
{
    try {
        if (\WHMCS\Module\Server\Bladecp\Helpers\ProductType::isUsage(\WHMCS\Module\Server\Bladecp\Helpers\ProductType::getFromParams($params))) {
            return ['BladeCP' => \WHMCS\Module\Server\Bladecp\Ui\UsageAdminPanel::render($params)];
        }
        return [
            'BladeCP' =>
                \WHMCS\Module\Server\Bladecp\Ui\AdminPanel::render($params),
        ];
    } catch (\Throwable) {
        return [];
    }
}

/** Saves the GPU and AI limits edited in the admin tab. */
function bladecp_AdminServicesTabFieldsSave(array $params): void
{
    try {
        if (\WHMCS\Module\Server\Bladecp\Helpers\ProductType::isUsage(\WHMCS\Module\Server\Bladecp\Helpers\ProductType::getFromParams($params))) {
            \WHMCS\Module\Server\Bladecp\Ui\UsageAdminPanel::save($params, $_POST);
        }
    } catch (\Throwable) {
        // WHMCS offers no error channel here; the tab shows the saved state.
    }
}

function bladecp_TestConnection(array $params): array
{
    return bladecp_dispatch('TestConnection', $params);
}

/**
 * `_ListAccounts` (Shared) — Server Sync (WHMCS 7.8+). Lista as provisões do
 * partner (GET /provisions) no contrato `{success, accounts:[{domain,...}]}`
 * pra o WHMCS reconciliar serviço ↔ provisão (casa por `domain`, ver MetaData).
 */
function bladecp_ListAccounts(array $params)
{
    return bladecp_dispatch('ListAccounts', $params);
}

/**
 * `_UsageUpdate` (Shared). O WHMCS chama uma vez por servidor
 * (cron diário); atualiza `tblhosting.{disk,bw}usage/limit` de todos os
 * serviços BladeCP do servidor a partir do uso vivo do backend, pra
 * alimentar a cobrança de overage. Fail-soft (não derruba o cron).
 */
function bladecp_UsageUpdate(array $params)
{
    return bladecp_dispatch('UsageUpdate', $params);
}

function bladecp_CreateAccount(array $params)
{
    return bladecp_dispatch('CreateAccount', $params);
}

function bladecp_SuspendAccount(array $params)
{
    return bladecp_dispatch('SuspendAccount', $params);
}

function bladecp_UnsuspendAccount(array $params)
{
    return bladecp_dispatch('UnsuspendAccount', $params);
}

function bladecp_TerminateAccount(array $params)
{
    return bladecp_dispatch('TerminateAccount', $params);
}

function bladecp_ChangePackage(array $params)
{
    return bladecp_dispatch('ChangePackage', $params);
}

/**
 * Botões administrativos para cancelamento dirigido por cobrança. O WHMCS
 * os despacha pelo
 * framework admin (com o token CSRF dele) chamando `bladecp_<suffix>`.
 * `Terminate` (destrutivo) segue sendo o botão nativo de destruição.
 */
function bladecp_AdminCustomButtonArray(array $params = []): array
{
    // Labels follow the administrator language; the values are the stable
    // callback names WHMCS posts back.
    // GPU and AI have no billing cycle to cancel: usage is paid from credit.
    try {
        $type = \WHMCS\Module\Server\Bladecp\Helpers\ProductType::getFromParams($params);
    } catch (\Throwable) {
        $type = '';
    }
    if ($type === \WHMCS\Module\Server\Bladecp\Helpers\ProductType::GPU) {
        return [\WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.hibernate_all') => 'HibernateAll'];
    }
    if ($type === \WHMCS\Module\Server\Bladecp\Helpers\ProductType::AI) {
        return [];
    }
    if ($type === \WHMCS\Module\Server\Bladecp\Helpers\ProductType::VIBE) {
        // A paid plan is delivered only after payment. These record or
        // withdraw an administrator's explicit exception for one service.
        return [
            \WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.cancel_cycle_end') => 'CancelAtCycleEnd',
            \WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.cancel_now') => 'CancelNow',
            \WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.vibe_authorize') => 'AuthorizeWithoutPayment',
            \WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.vibe_authorization_remove') => 'RemovePaymentAuthorization',
        ];
    }
    return [
        \WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.cancel_cycle_end') => 'CancelAtCycleEnd',
        \WHMCS\Module\Server\Bladecp\Helpers\AdminText::t('button.cancel_now') => 'CancelNow',
    ];
}

function bladecp_HibernateAll(array $params)
{
    return bladecp_dispatch('HibernateAll', $params);
}

function bladecp_CancelAtCycleEnd(array $params)
{
    return bladecp_dispatch('CancelAtCycleEnd', $params);
}

function bladecp_CancelNow(array $params)
{
    return bladecp_dispatch('CancelNow', $params);
}

function bladecp_AuthorizeWithoutPayment(array $params)
{
    return bladecp_dispatch('AuthorizeWithoutPayment', $params);
}

function bladecp_RemovePaymentAuthorization(array $params)
{
    return bladecp_dispatch('RemovePaymentAuthorization', $params);
}

function bladecp_ChangePassword(array $params)
{
    return bladecp_dispatch('ChangePassword', $params);
}

function bladecp_ServiceSingleSignOn(array $params): array
{
    return bladecp_dispatch('ServiceSingleSignOn', $params);
}

if (!function_exists('bladecp_ClientArea')) {
    function bladecp_ClientArea(array $params)
    {
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'wordpress'
            && class_exists(\WHMCS\Module\Addon\Bladecp\WordPress\ClientArea::class)) {
            return \WHMCS\Module\Addon\Bladecp\WordPress\ClientArea::render();
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'fast-deploy'
            && class_exists(\WHMCS\Module\Addon\Bladecp\FastDeployClientArea::class)) {
            return \WHMCS\Module\Addon\Bladecp\FastDeployClientArea::render();
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp' && function_exists('bladecp_federation_clientarea')
            && (in_array((string) ($_GET['action'] ?? ''), ['vibe-federation', 'vibe-admin-support'], true) || \WHMCS\Module\Addon\Bladecp\FederationFlow::handlesCallback($_GET))) {
            return bladecp_federation_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'panel-admin-access'
            && function_exists('bladecp_panel_admin_access_clientarea')) {
            return bladecp_panel_admin_access_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'vibe-service-identity'
            && function_exists('bladecp_vibe_service_identity_clientarea')) {
            return bladecp_vibe_service_identity_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && ((string) ($_GET['action'] ?? '') === 'usage-identity'
                || ((string) ($_GET['action'] ?? '') === 'vibe-identity-callback'
                    && (($_SESSION['bladecp_usage_identity_context']['route'] ?? '') === 'usage-identity')))
            && function_exists('bladecp_usage_identity_clientarea')) {
            return bladecp_usage_identity_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'vibe-identity-callback'
            && is_array($_SESSION['bladecp_vibe_service_identity_context'] ?? null)
            && (($_SESSION['bladecp_vibe_service_identity_context']['route'] ?? '') === 'vibe-service-identity')
            && function_exists('bladecp_vibe_service_identity_clientarea')) {
            return bladecp_vibe_service_identity_clientarea($params);
        }
        // The legacy Vibe Free identity callback shares the action name with
        // the service identity flow; without that flow's session context it
        // belongs to Vibe Free, exactly as in the addon's definition.
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && in_array((string) ($_GET['action'] ?? ''), ['vibe-free', 'vibe-identity-callback'], true)
            && function_exists('bladecp_vibe_free_clientarea')) {
            return bladecp_vibe_free_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'commercial-handoff'
            && function_exists('bladecp_commercial_handoff_clientarea')) {
            return bladecp_commercial_handoff_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'commercial-upgrade'
            && function_exists('bladecp_commercial_upgrade_clientarea')) {
            return bladecp_commercial_upgrade_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'vibe-context-reauthorize'
            && function_exists('bladecp_vibe_context_reauthorize_clientarea')) {
            return bladecp_vibe_context_reauthorize_clientarea($params);
        }
        if ((string) ($_GET['m'] ?? '') === 'bladecp'
            && (string) ($_GET['action'] ?? '') === 'claim'
            && function_exists('bladecp_migration_claim_clientarea')) {
            return bladecp_migration_claim_clientarea($params);
        }

        return bladecp_dispatch('ClientArea', $params);
    }
}
