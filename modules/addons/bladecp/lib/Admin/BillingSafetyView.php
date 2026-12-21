<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Bladecp\Admin;

use WHMCS\Module\Addon\Bladecp\BillingSafety;
use WHMCS\Module\Server\Bladecp\Helpers\CommercialEntitlement;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Billing safety panel of the Diagnostics tab: paid products set up on order and unpaid active services. */
final class BillingSafetyView
{
    public static function render(string $base): string
    {
        $inventory = BillingSafety::inventory();
        $scan = BillingSafety::lastScan();
        $attention = $inventory['vibe'] !== [] || $inventory['infra'] !== [] || ($scan !== null && $scan['unentitled'] > 0);

        return '<section class="bcp-diagnostic-section" id="bcp-billing-safety" aria-labelledby="bcp-billing-safety-title">'
            . self::flash()
            . '<div class="bcp-section-heading"><div><span class="bcp-eyebrow">' . Layout::escape(I18n::t('diagnostics.billing.eyebrow')) . '</span>'
            . '<h4 id="bcp-billing-safety-title">' . Layout::escape(I18n::t('diagnostics.billing.title')) . '</h4>'
            . '<p>' . Layout::escape(I18n::t('diagnostics.billing.description')) . '</p></div>'
            . '<span class="bcp-badge ' . ($attention ? 'is-warn' : 'is-ok') . '">'
            . Layout::escape(I18n::t($attention ? 'diagnostics.billing.attention' : 'diagnostics.billing.ok')) . '</span></div>'
            . self::vibe($base, $inventory['vibe'])
            . self::servers($base, $inventory['infra'])
            . self::undo($base, $inventory['backup'])
            . self::scan($base, $scan)
            . '</section>';
    }

    /** Called after the native admin permission and CSRF checks. Returns the redirect query. */
    public static function handle(string $action): string
    {
        if ($action === 'billing-safety-apply' || $action === 'billing-safety-apply-servers') {
            $result = BillingSafety::apply($action === 'billing-safety-apply' ? BillingSafety::VIBE : BillingSafety::SERVERS);
            return $result['ok'] ? '&billing=applied&count=' . $result['changed'] : '&billing_error=failed';
        }
        if ($action === 'billing-safety-revert') {
            $result = BillingSafety::revert();
            return $result['ok'] ? '&billing=reverted&count=' . $result['restored'] . '&kept=' . $result['kept'] : '&billing_error=failed';
        }
        if ($action === 'billing-safety-scan') {
            return BillingSafety::scan()['ok'] ? '&billing=scanned' : '&billing_error=failed';
        }
        return '&billing_error=failed';
    }

    /** @param list<array{id:int,name:string}> $products */
    private static function vibe(string $base, array $products): string
    {
        $html = '<h5 class="bcp-billing-subtitle">' . Layout::escape(I18n::t('diagnostics.billing.vibe_title')) . '</h5>';
        if ($products === []) {
            $html .= '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.vibe_none')) . '</p>';
        } else {
            $html .= self::products($products)
                . '<div class="bcp-cron-activation">' . self::button($base, 'billing-safety-apply', 'diagnostics.billing.apply', 'btn-primary')
                . '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.vibe_help')) . '</p></div>';
        }
        return $html;
    }

    /** @param list<array{id:int,name:string,type:string}> $products */
    private static function servers(string $base, array $products): string
    {
        if ($products === []) {
            return '';
        }
        return '<h5 class="bcp-billing-subtitle">' . Layout::escape(I18n::t('diagnostics.billing.infra_title')) . '</h5>'
            . self::products($products)
            . '<div class="bcp-cron-activation">' . self::button($base, 'billing-safety-apply-servers', 'diagnostics.billing.apply_servers', 'btn-primary')
            . '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.infra_help')) . '</p></div>';
    }

    /** @param array<int,string> $backup Covers both groups: one undo for every product the module moved. */
    private static function undo(string $base, array $backup): string
    {
        if ($backup === []) {
            return '';
        }
        return '<div class="bcp-cron-activation">' . self::button($base, 'billing-safety-revert', 'diagnostics.billing.revert', 'btn-default')
            . '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.backup_help', ['count' => (string) count($backup)])) . '</p></div>';
    }

    /** @param array{at:int,checked:int,unentitled:int,reasons:array<string,int>,services:list<array{serviceId:int,clientId:int}>,partial:bool}|null $scan */
    private static function scan(string $base, ?array $scan): string
    {
        $html = '<h5 class="bcp-billing-subtitle">' . Layout::escape(I18n::t('diagnostics.billing.scan_title')) . '</h5>';
        if ($scan === null) {
            $html .= '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.scan_never')) . '</p>';
        } else {
            $html .= '<p>' . Layout::escape(I18n::t('diagnostics.billing.scan_summary', [
                'time' => $scan['at'] > 0 ? date('Y-m-d H:i', $scan['at']) : '',
                'checked' => (string) $scan['checked'],
                'unentitled' => (string) $scan['unentitled'],
            ])) . '</p>';
            if ($scan['partial']) {
                $html .= '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.scan_partial', ['limit' => (string) BillingSafety::SCAN_LIMIT])) . '</p>';
            }
            if ($scan['unentitled'] > 0) {
                $reasons = '';
                foreach ($scan['reasons'] as $reason => $count) {
                    $label = $reason === CommercialEntitlement::UNVERIFIABLE ? 'diagnostics.billing.reason_unverifiable' : 'diagnostics.billing.reason_awaiting_payment';
                    $reasons .= '<li>' . Layout::escape(I18n::t($label, ['count' => (string) $count])) . '</li>';
                }
                $links = '';
                foreach ($scan['services'] as $service) {
                    $links .= '<li><a href="clientsservices.php?userid=' . $service['clientId'] . '&amp;id=' . $service['serviceId'] . '">'
                        . Layout::escape(I18n::t('diagnostics.billing.service_link', ['service' => (string) $service['serviceId']])) . '</a></li>';
                }
                $html .= '<ul class="bcp-billing-list">' . $reasons . '</ul>'
                    . '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.scan_services_help')) . '</p>'
                    . '<ul class="bcp-billing-list bcp-billing-services">' . $links . '</ul>';
            }
        }
        return $html . '<div class="bcp-cron-activation">' . self::button($base, 'billing-safety-scan', 'diagnostics.billing.scan', 'btn-default')
            . '<p class="bcp-experience-help">' . Layout::escape(I18n::t('diagnostics.billing.scan_help')) . '</p></div>';
    }

    /** @param list<array{id:int,name:string}> $products */
    private static function products(array $products): string
    {
        $items = '';
        foreach ($products as $product) {
            $name = $product['name'] !== '' ? $product['name'] : I18n::t('diagnostics.billing.unnamed');
            $items .= '<li><a href="configproducts.php?action=edit&amp;id=' . $product['id'] . '">#' . $product['id'] . ' ' . Layout::escape($name) . '</a></li>';
        }
        return '<ul class="bcp-billing-list">' . $items . '</ul>';
    }

    private static function button(string $base, string $action, string $label, string $class): string
    {
        return '<form method="post" action="' . Layout::escape($base) . '">' . Layout::token()
            . '<input type="hidden" name="action" value="' . Layout::escape($action) . '">'
            . '<button type="submit" class="btn ' . $class . '">' . Layout::escape(I18n::t($label)) . '</button></form> ';
    }

    private static function flash(): string
    {
        $done = (string) ($_GET['billing'] ?? '');
        $count = max(0, (int) ($_GET['count'] ?? 0));
        $kept = max(0, (int) ($_GET['kept'] ?? 0));
        $message = match ($done) {
            'applied' => $count > 0 ? I18n::t('diagnostics.billing.flash_applied', ['count' => (string) $count]) : I18n::t('diagnostics.billing.flash_nothing'),
            'reverted' => I18n::t('diagnostics.billing.flash_reverted', ['count' => (string) $count, 'kept' => (string) $kept]),
            'scanned' => I18n::t('diagnostics.billing.flash_scanned'),
            default => '',
        };
        if ($message !== '') {
            return '<div class="bcp-flash bcp-flash-ok">' . Layout::icon('check') . '<div>' . Layout::escape($message) . '</div></div>';
        }
        if ((string) ($_GET['billing_error'] ?? '') !== '') {
            return '<div class="bcp-flash bcp-flash-no"><span class="bcp-pf-x">!</span><div>' . Layout::escape(I18n::t('diagnostics.billing.error_failed')) . '</div></div>';
        }
        return '';
    }
}
