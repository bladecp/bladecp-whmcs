<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Ui;

use WHMCS\Module\Server\Bladecp\Helpers\ClientLocale;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;
use WHMCS\Module\Server\Bladecp\Usage\UsageText;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Client area of the GPU and AI products: summary, credit available with
 * the native "Add Funds", and "Open panel". No key, IP or machine access
 * ever passes through WHMCS; all of it lives in the panel.
 *
 * `$d`: capability, serviceId, status (local), pendingIdentity, identityUrl,
 * token (hidden CSRF input), view (UsageAccountView data or null),
 * creditCents, currency, addFundsUrl, embedded.
 *
 * `embedded`: the client area theme already frames the module output in a
 * card of its own and shows the credit, "Add Funds" and "Open panel"
 * (ThemeFrame::embedded()). The module then drops its frame, header, hero
 * and footer and keeps only the figures and the account link form.
 */
final class UsagePanel
{
    public static function render(array $d, string $language = 'en'): string
    {
        $locale = ClientLocale::normalize($language);
        $t = static fn (string $key, array $replace = []): string => ClientText::get($key, $replace, $locale);
        $h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $capability = ($d['capability'] ?? '') === 'ai' ? 'ai' : 'gpu';
        $title = $t('usage_title_' . $capability);
        $serviceId = (int) ($d['serviceId'] ?? 0);
        $view = is_array($d['view'] ?? null) ? $d['view'] : null;
        $currency = strtoupper((string) ($view['currency'] ?? $d['currency'] ?? ''));
        $pending = !empty($d['pendingIdentity']);
        $embedded = !empty($d['embedded']);

        $capabilityStatus = $pending ? 'pending'
            : strtolower((string) (is_array($view['capabilities'][$capability] ?? null)
                ? ($view['capabilities'][$capability]['status'] ?? '') : ($d['status'] ?? '')));
        [$badgeClass, $badgeKey] = match ($capabilityStatus) {
            'active' => ['is-ok', 'usage_status_active'],
            'suspended' => ['is-warn', 'usage_status_suspended'],
            'terminating' => ['is-warn', 'usage_status_terminating'],
            'terminated' => ['is-err', 'usage_status_terminated'],
            default => ['', 'usage_status_pending'],
        };

        $actions = '';
        $body = '';
        $headline = '';
        $i = 0;
        $row = static function (string $label, string $valueHtml) use (&$i, $h): string {
            return '<div class="bcp-row" style="--bcp-i:' . $i++ . '"><span class="bcp-row-k">' . $h($label)
                . '</span><span class="bcp-row-v">' . $valueHtml . '</span></div>';
        };

        if ($pending) {
            $body = '<div class="bcp-sec">' . $h($t('usage_link_title')) . '</div>'
                . '<p>' . $h($t('usage_link_text')) . '</p>'
                . '<form method="post" action="' . $h((string) ($d['identityUrl'] ?? '')) . '">'
                . (string) ($d['token'] ?? '')
                . '<input type="hidden" name="bladecp_action" value="usage_identity_start">'
                . '<input type="hidden" name="serviceid" value="' . $serviceId . '">'
                . '<button type="submit" class="bcp-btn">' . Icons::get('plug', 15) . $h($t('usage_link_button')) . '</button>'
                . '</form>';
        } elseif ($view === null) {
            $body = '<div class="bcp-empty-state">' . $h($t('usage_unavailable')) . '</div>';
        } else {
            $ceiling = is_array($view['ceiling'] ?? null) ? $view['ceiling'] : [];
            $spend = is_array($view['spend'] ?? null) ? $view['spend'] : [];
            $money = static fn (int $micros): string => UsageText::money($micros, $currency, $locale);
            $headline = $money(max(0, (int) ($ceiling['availableMicros'] ?? 0)));
            $cards = [
                $embedded
                    ? [$t('usage_available'), $headline]
                    : [$t('usage_credit'), isset($d['creditCents']) ? UsageText::cents((int) $d['creditCents'], $currency, $locale) : '-'],
                [$t('usage_spend_today'), $money((int) ($spend['todayMicros'] ?? 0))],
                [$t('usage_spend_month'), $money((int) ($spend['monthMicros'] ?? 0))],
            ];
            $state = strtolower((string) ($ceiling['state'] ?? 'unknown'));
            $body = '<div class="bcp-usage-grid bcp-usage-3">';
            foreach ($cards as [$label, $value]) {
                $body .= '<article class="bcp-usage-card' . ($state === 'exhausted' ? ' is-critical' : ($state === 'low' ? ' is-warning' : ''))
                    . '"><span class="bcp-usage-label">' . $h($label) . '</span><strong>' . $h($value) . '</strong></article>';
            }
            $body .= '</div>';
            $facts = $row($t('usage_state'), $h($t('usage_state_' . (in_array($state, ['ok', 'low', 'exhausted', 'stale'], true) ? $state : 'unknown'))));
            if ($capability === 'gpu') {
                $machines = is_array($view['machines'] ?? null) ? $view['machines'] : [];
                $facts .= $row($t('usage_machines'), $h($t('usage_machines_value', [
                    'running' => (int) ($machines['running'] ?? 0),
                    'hibernated' => (int) ($machines['hibernated'] ?? 0),
                ])));
            } else {
                $keys = is_array($view['keys'] ?? null) ? $view['keys'] : [];
                $facts .= $row($t('usage_keys'), $h($t('usage_keys_value', ['count' => (int) ($keys['active'] ?? 0)])));
            }
            $body .= '<div class="bcp-grid bcp-context-grid">' . $facts . '</div>'
                . ($embedded ? '' : '<p class="bcp-muted bcp-usage-note">' . $h($t('usage_how_it_works')) . '</p>');
            if ($capabilityStatus === 'suspended') {
                $body .= '<div class="bcp-usage-alert">' . $h($t('usage_suspended_text')) . '</div>';
            }
            $addFunds = trim((string) ($d['addFundsUrl'] ?? '')) !== '' ? (string) $d['addFundsUrl'] : 'clientarea.php?action=addfunds';
            if (in_array($capabilityStatus, ['active', 'suspended'], true) && $serviceId > 0) {
                $actions .= '<a class="bcp-btn" href="clientarea.php?action=productdetails&amp;id=' . $serviceId
                    . '&amp;dosinglesignon=1">' . Icons::get('external-link', 15) . $h($t('usage_open_panel')) . '</a>';
            }
            $actions .= '<a class="bcp-btn" href="' . $h($addFunds) . '">' . Icons::get('wallet', 15) . $h($t('usage_add_funds')) . '</a>';
        }

        $style = '<style>' . Assets::css()
            . '.bcp-usage-headline{font-size:22px;line-height:1.2;letter-spacing:-.01em}'
            . '.bcp-usage-grid.bcp-usage-3{grid-template-columns:repeat(3,minmax(0,1fr))}'
            . '.bcp-usage-3+.bcp-context-grid{margin-top:8px}.bcp-shell .bcp-usage-note{margin-top:10px}'
            . '.bcp-shell button.bcp-btn{display:inline-flex;align-items:center;gap:6px;margin-top:12px;padding:5px 11px;'
            . 'border-radius:var(--bcp-r-sm);font:inherit;font-size:12.5px;font-weight:bold;cursor:pointer;color:var(--bcp-accent-deep);'
            . 'background:rgba(79,70,229,.10);border:1px solid rgba(79,70,229,.22)}'
            . '.bcp-shell button.bcp-btn:hover,.bcp-shell button.bcp-btn:focus{background:rgba(79,70,229,.16);border-color:rgba(79,70,229,.34)}'
            . '@media (max-width:760px){.bcp-usage-grid.bcp-usage-3{grid-template-columns:1fr}}'
            . '.bcp-shell.bcp-usage-embedded{background:transparent}.bcp-usage-embedded .bcp-usage-grid{margin-top:0}</style>';
        if ($embedded) {
            return '<div class="bcp-shell bcp-usage-embedded">' . $style
                . '<span class="bcp-sr">' . $h($title . ': ' . $t($badgeKey)) . '</span>'
                . $body . '</div>';
        }

        return '<div class="bcp-shell">' . $style
            . '<div class="bcp-head">' . Brand::logo(24)
            . '<span class="bcp-badge ' . $badgeClass . '">' . $h($t($badgeKey)) . '</span></div>'
            . '<div class="bcp-card"><div class="bcp-hero"><div class="bcp-hero-copy">'
            . '<span>' . $h($title) . '</span>'
            . ($headline !== ''
                ? '<strong class="bcp-usage-headline">' . $h($headline) . '</strong><small>' . $h($t('usage_available')) . '</small>'
                : '')
            . '</div>'
            . ($actions !== '' ? '<div class="bcp-actions bcp-hero-actions">' . $actions . '</div>' : '')
            . '</div><div class="bcp-card-bd">' . $body
            . '<div class="bcp-foot">' . Brand::logo(15) . '</div>'
            . '</div></div></div>';
    }
}
