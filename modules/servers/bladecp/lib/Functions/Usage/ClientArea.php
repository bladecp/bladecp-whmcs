<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Functions\Usage;

use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\ClientLocale;
use WHMCS\Module\Server\Bladecp\Ui\ThemeFrame;
use WHMCS\Module\Server\Bladecp\Ui\UsagePanel;
use WHMCS\Module\Server\Bladecp\Usage\CeilingReporter;
use WHMCS\Module\Server\Bladecp\Usage\ClientCredit;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Client area summary of a GPU or AI product. Opening it reports the credit. */
final class ClientArea
{
    public static function run(array $params): array
    {
        $serviceId = UsageService::serviceId($params);
        $clientId = UsageService::clientId($params);
        $capability = UsageService::capability($params);
        $locale = ClientLocale::resolve($params, is_array($_SESSION ?? null) ? $_SESSION : []);
        $local = UsageStore::service($serviceId);
        $uuid = UsageService::accountUuid($params);
        $pending = $uuid === null && ($local['state'] ?? '') === UsageStore::PENDING_IDENTITY;

        $view = null;
        $credit = null;
        if ($uuid !== null) {
            try {
                // The customer looks at the credit: BladeCP should see the same.
                CeilingReporter::reportClient($clientId, 'client_area');
            } catch (\Throwable) {
            }
            try {
                $raw = UsageService::api($params)->account($uuid);
                $view = UsageApi::view($raw) === null ? null : $raw;
            } catch (\Throwable) {
                $view = null;
            }
            $credit = ClientCredit::read($clientId);
        }
        $html = UsagePanel::render([
            'capability' => $capability,
            'serviceId' => $serviceId,
            'status' => (string) ($local['state'] ?? ''),
            'pendingIdentity' => $pending,
            'identityUrl' => ServiceSingleSignOn::identityUrl($serviceId),
            'token' => function_exists('generate_token') ? (string) generate_token('form') : '',
            'view' => $view,
            'creditCents' => $credit['creditCents'] ?? null,
            'currency' => $credit['currency'] ?? '',
            'addFundsUrl' => ClientCredit::addFundsUrl() ?? '',
            'embedded' => ThemeFrame::embedded(),
        ], $locale);
        $vars = ['bladecpHtml' => $html, 'status' => (string) ($local['state'] ?? ''), 'primaryDomain' => ''];
        return ['templatefile' => 'clientarea', 'vars' => $vars, 'templateVariables' => $vars];
    }
}
