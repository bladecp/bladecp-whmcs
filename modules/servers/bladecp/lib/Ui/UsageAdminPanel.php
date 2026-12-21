<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Ui;

use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\AdminText;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Usage\UsageService;
use WHMCS\Module\Server\Bladecp\Usage\UsageStore;
use WHMCS\Module\Server\Bladecp\Usage\UsageText;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Admin tab of a GPU or AI service: account state, credit and spend, the
 * last 30 days, the partner limits (editable) and the machines or keys.
 * Never shows IP, SSH, key text or the customer's global identity.
 */
final class UsageAdminPanel
{
    private const FIELDS = [
        'daily' => 'bladecp_usage_daily_cap',
        'monthly' => 'bladecp_usage_monthly_cap',
        'machines' => 'bladecp_usage_max_machines',
        'version' => 'bladecp_usage_version',
    ];

    /** @param array<string,mixed> $params */
    public static function render(array $params, ?array $data = null): string
    {
        $data ??= self::load($params);
        $h = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $t = static fn (string $key, array $replace = []): string => AdminText::t($key, $replace);
        $capability = (string) ($data['capability'] ?? 'gpu');
        $view = is_array($data['view'] ?? null) ? $data['view'] : null;
        $local = is_array($data['local'] ?? null) ? $data['local'] : [];
        $currency = strtoupper((string) ($view['currency'] ?? ''));
        $locale = AdminText::locale() === 'portuguese-br' ? 'pt-BR' : (AdminText::locale() === 'spanish' ? 'es' : 'en');
        $money = static fn ($micros): string => $micros === null ? '—' : UsageText::money((int) $micros, $currency, $locale);
        $i = 0;
        $row = static function (string $label, string $valueHtml) use (&$i, $h): string {
            return '<div class="bcp-row" style="--bcp-i:' . $i++ . '"><span class="bcp-row-k">' . $h($label)
                . '</span><span class="bcp-row-v">' . $valueHtml . '</span></div>';
        };

        $state = (string) ($local['state'] ?? '');
        $status = $view !== null && is_array($view['capabilities'][$capability] ?? null)
            ? (string) $view['capabilities'][$capability]['status'] : $state;
        $badge = match ($status) {
            'active' => 'is-ok',
            'suspended', 'terminating', UsageStore::PENDING_IDENTITY => 'is-warn',
            'terminated', 'review' => 'is-err',
            default => '',
        };

        $stateLabel = static function (string $value) use ($t): string {
            $key = 'usage.admin.state.' . $value;
            $text = $t($key);
            return $text === $key ? $value : $text;
        };
        $body = '';
        if ($state === UsageStore::PENDING_IDENTITY) {
            $body .= '<div class="bcp-usage-alert">' . $h($t('usage.admin.pending_identity')) . '</div>';
        } elseif ($state === 'review') {
            $body .= '<div class="bcp-usage-alert">' . $h($t('usage.admin.review', ['code' => (string) ($local['last_error'] ?? 'review')])) . '</div>';
        }
        if (!empty($data['notice'])) {
            $body .= '<div class="bcp-usage-alert">' . $h((string) $data['notice']) . '</div>';
        }

        if ($view === null) {
            if ($state !== UsageStore::PENDING_IDENTITY) {
                $body .= '<div class="bcp-empty-state">' . $h($t('usage.admin.unavailable')) . '</div>';
            }
        } else {
            $ceiling = is_array($view['ceiling'] ?? null) ? $view['ceiling'] : [];
            $spend = is_array($view['spend'] ?? null) ? $view['spend'] : [];
            $limits = is_array($view['limits'] ?? null) ? $view['limits'] : [];
            $body .= '<div class="bcp-grid">'
                . $row($t('usage.admin.account'), '<span class="mono">' . $h((string) ($view['uuid'] ?? '')) . '</span>')
                . $row($t('usage.admin.status'), '<span class="bcp-badge ' . $badge . '">' . $h($stateLabel($status)) . '</span>')
                . $row($t('usage.admin.credit'), $h(isset($ceiling['creditCents']) ? UsageText::cents((int) $ceiling['creditCents'], $currency, $locale) : '—'))
                . $row($t('usage.admin.available'), $h($money($ceiling['availableMicros'] ?? null)))
                . $row($t('usage.admin.unsettled'), $h($money($ceiling['unsettledMicros'] ?? null)))
                . $row($t('usage.admin.reserve'), $h($money($ceiling['reserveMicros'] ?? null)))
                . $row($t('usage.admin.ceiling_state'), $h($stateLabel('ceiling_' . (string) ($ceiling['state'] ?? 'unknown'))))
                . $row($t('usage.admin.spend_today'), $h($money($spend['todayMicros'] ?? null)))
                . $row($t('usage.admin.spend_month'), $h($money($spend['monthMicros'] ?? null)))
                . '</div>';

            $usage = is_array($data['usage'] ?? null) ? $data['usage'] : null;
            if ($usage !== null) {
                $totals = is_array($usage['totals'] ?? null) ? $usage['totals'] : [];
                $body .= '<div class="bcp-sec">' . $h($t('usage.admin.usage_title')) . '</div><div class="bcp-grid">'
                    . $row($t('usage.admin.usage_sale'), $h($money($totals['totalMicros'] ?? null)))
                    . $row($t('usage.admin.usage_wholesale'), $h(isset($totals['wholesaleMicros'])
                        ? UsageText::money((int) $totals['wholesaleMicros'], (string) ($usage['wholesaleCurrency'] ?? $currency), $locale) : '—'))
                    . $row($t('usage.admin.usage_debited'), $h(isset($usage['debitedCents']) ? UsageText::cents((int) $usage['debitedCents'], $currency, $locale) : '—'))
                    . $row($t('usage.admin.usage_pending'), $h(isset($usage['pendingCents']) ? UsageText::cents((int) $usage['pendingCents'], $currency, $locale) : '—'))
                    . '</div>';
            }

            $major = static function ($micros): string {
                if (!is_int($micros)) {
                    return '';
                }
                $cents = intdiv($micros, 10000);
                return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
            };
            $input = static fn (string $name, string $value, string $mode) => '<input type="text" class="form-control input-150" inputmode="' . $mode
                . '" name="' . $name . '" value="' . $h($value) . '" autocomplete="off">';
            $body .= '<div class="bcp-sec">' . $h($t('usage.admin.limits')) . '</div>'
                . '<p class="muted">' . $h($t('usage.admin.limits_hint')) . '</p><div class="bcp-grid">'
                . $row($t('usage.admin.daily_cap') . ' (' . $currency . ')', $input(self::FIELDS['daily'], $major($limits['dailySpendCapMicros'] ?? null), 'decimal'))
                . $row($t('usage.admin.monthly_cap') . ' (' . $currency . ')', $input(self::FIELDS['monthly'], $major($limits['monthlySpendCapMicros'] ?? null), 'decimal'));
            if ($capability === 'gpu') {
                $max = $limits['maxConcurrentMachines'] ?? null;
                $body .= $row($t('usage.admin.max_machines'), $input(self::FIELDS['machines'], is_int($max) ? (string) $max : '', 'numeric'));
            }
            $body .= '</div><input type="hidden" name="' . self::FIELDS['version'] . '" value="' . (int) ($view['resourceVersion'] ?? 0) . '">';

            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $body .= '<div class="bcp-sec">' . $h($t($capability === 'gpu' ? 'usage.admin.machines' : 'usage.admin.keys')) . '</div>';
            if ($items === []) {
                $body .= '<p class="muted">' . $h($t('usage.admin.none')) . '</p>';
            } else {
                $head = $capability === 'gpu'
                    ? [$t('usage.admin.col_name'), $t('usage.admin.col_state'), $t('usage.admin.col_gpu'), $t('usage.admin.col_hour'), $t('usage.admin.col_month')]
                    : [$t('usage.admin.col_name'), $t('usage.admin.col_state'), $t('usage.admin.col_spent'), $t('usage.admin.col_cap')];
                $body .= '<div class="bcp-usage-table-wrap"><table class="bcp-usage-table"><thead><tr>';
                foreach ($head as $label) {
                    $body .= '<th>' . $h($label) . '</th>';
                }
                $body .= '</tr></thead><tbody>';
                foreach (array_slice($items, 0, 50) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $cells = $capability === 'gpu'
                        ? [
                            (string) ($item['name'] ?? ''),
                            $stateLabel((string) ($item['state'] ?? '')),
                            trim((int) ($item['gpuCount'] ?? 1) . ' x ' . (string) ($item['gpuLabel'] ?? '')),
                            $money(is_array($item['sale'] ?? null) ? ($item['sale']['hourMicros'] ?? null) : null),
                            $money($item['monthSaleMicros'] ?? null),
                        ]
                        : [
                            (string) ($item['name'] ?? ''),
                            $stateLabel('key_' . (string) ($item['status'] ?? '')),
                            $money($item['spentThisMonthMicros'] ?? null),
                            $money($item['spendCapMicros'] ?? null),
                        ];
                    $body .= '<tr>';
                    foreach ($cells as $cell) {
                        $body .= '<td>' . $h($cell) . '</td>';
                    }
                    $body .= '</tr>';
                }
                $body .= '</tbody></table></div>';
            }
        }

        $title = $t($capability === 'ai' ? 'usage.admin.title_ai' : 'usage.admin.title_gpu');
        return '<div class="bcp-shell"><style>' . Assets::css() . self::css() . '</style>'
            . '<div class="bcp-head">' . Brand::logo(26)
            . '<span class="bcp-badge ' . $badge . '">' . $h($status !== '' ? $stateLabel($status) : '-') . '</span></div>'
            . '<div class="bcp-card"><div class="bcp-card-hd"><div><h3>' . $h($title) . '</h3></div></div>'
            . '<div class="bcp-card-bd">' . $body . '</div></div></div>';
    }

    /**
     * Reads what the tab shows. Every call is fail-soft: a missing part is
     * shown as unavailable, never as an error on the WHMCS screen.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function load(array $params): array
    {
        $capability = UsageService::capability($params);
        $serviceId = UsageService::serviceId($params);
        $data = ['capability' => $capability, 'local' => UsageStore::service($serviceId), 'view' => null, 'usage' => null, 'items' => [], 'notice' => ''];
        if (isset($_SESSION['bladecp_usage_admin_notice'][$serviceId])) {
            $data['notice'] = (string) $_SESSION['bladecp_usage_admin_notice'][$serviceId];
            unset($_SESSION['bladecp_usage_admin_notice'][$serviceId]);
        }
        $uuid = UsageService::accountUuid($params);
        if ($uuid === null) {
            return $data;
        }
        $api = UsageService::api($params);
        try {
            $raw = $api->account($uuid);
            $data['view'] = UsageApi::view($raw) === null ? null : $raw;
        } catch (\Throwable) {
            return $data;
        }
        try {
            $data['usage'] = $api->usage($uuid, gmdate('Y-m-d', time() - 29 * 86400), gmdate('Y-m-d'), 'day');
        } catch (\Throwable) {
        }
        try {
            $data['items'] = $capability === 'gpu' ? $api->machines($uuid) : $api->keys($uuid);
        } catch (\Throwable) {
        }
        return $data;
    }

    /**
     * Saves the limits typed in the tab. Only changed fields go to the API;
     * an empty field clears the limit. Returns the administrator message.
     *
     * @param array<string,mixed> $params
     * @param array<string,mixed> $post
     */
    public static function save(array $params, array $post): string
    {
        $message = self::apply($params, $post);
        // WHMCS has no message channel on save: the next render shows it.
        if ($message !== '' && isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['bladecp_usage_admin_notice'][UsageService::serviceId($params)] = $message;
        }
        return $message;
    }

    /** @param array<string,mixed> $params @param array<string,mixed> $post */
    private static function apply(array $params, array $post): string
    {
        if (!array_key_exists(self::FIELDS['daily'], $post) && !array_key_exists(self::FIELDS['monthly'], $post)) {
            return '';
        }
        $uuid = UsageService::accountUuid($params);
        if ($uuid === null) {
            return AdminText::t('usage.error.usage_account_not_found');
        }
        $capability = UsageService::capability($params);
        $api = UsageService::api($params);
        try {
            $raw = $api->account($uuid);
        } catch (\Throwable) {
            return AdminText::t('usage.error.state_unavailable');
        }
        $current = is_array($raw['limits'] ?? null) ? $raw['limits'] : [];
        $changes = [];
        foreach (['daily' => 'dailySpendCapMicros', 'monthly' => 'monthlySpendCapMicros'] as $field => $key) {
            if (!array_key_exists(self::FIELDS[$field], $post)) {
                continue;
            }
            $typed = trim((string) $post[self::FIELDS[$field]]);
            $micros = $typed === '' ? null : UsageText::microsFromInput($typed);
            if ($typed !== '' && ($micros === null || $micros <= 0)) {
                return AdminText::t('usage.error.invalid_limit');
            }
            if (($current[$key] ?? null) !== $micros) {
                $changes[$key] = $micros;
            }
        }
        if ($capability === 'gpu' && array_key_exists(self::FIELDS['machines'], $post)) {
            $typed = trim((string) $post[self::FIELDS['machines']]);
            if ($typed !== '' && preg_match('/^[1-9][0-9]{0,2}$/', $typed) !== 1) {
                return AdminText::t('usage.error.invalid_limit');
            }
            $machines = $typed === '' ? null : (int) $typed;
            if (($current['maxConcurrentMachines'] ?? null) !== $machines) {
                $changes['maxConcurrentMachines'] = $machines;
            }
        }
        if ($changes === []) {
            return '';
        }
        $version = filter_var($post[self::FIELDS['version']] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            $api->updateLimits($uuid, $changes, $version === false ? null : (int) $version);
        } catch (\Throwable $error) {
            $code = UsageApi::errorCode($error);
            Logger::logCall('UsageUpdateLimits', ['serviceId' => UsageService::serviceId($params)], ['error' => $code !== '' ? $code : 'request_failed']);
            return \WHMCS\Module\Server\Bladecp\Functions\Usage\Lifecycle::errorText($code !== '' ? $code : 'request_failed');
        }
        Logger::logCall('UsageUpdateLimits', ['serviceId' => UsageService::serviceId($params)], ['fields' => array_keys($changes)]);
        return AdminText::t('usage.admin.limits_saved');
    }

    private static function css(): string
    {
        return '.bcp-usage-table-wrap{overflow-x:auto}'
            . '.bcp-usage-table{width:100%;border-collapse:collapse;font-size:13px}'
            . '.bcp-usage-table th,.bcp-usage-table td{padding:8px 10px;text-align:left;border-bottom:1px solid rgba(15,23,42,.08);white-space:nowrap}'
            . '.bcp-usage-table th{font-weight:600;color:#475569}'
            . '.bcp-shell .muted{color:#64748b}'
            . '.bcp-shell .bcp-row-v .form-control{width:140px;max-width:100%;display:inline-block}'
            . '.bcp-shell .bcp-row:has(.form-control) .bcp-row-k{flex:1 1 auto;min-width:0}'
            . '.bcp-shell .bcp-row:has(.form-control) .bcp-row-v{flex:0 1 140px}';
    }
}
