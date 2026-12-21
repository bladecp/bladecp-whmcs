<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The client's credit in WHMCS, through the native API.
 *
 * What the WHMCS credit test proved and this class relies on: the credit has
 * cents only (an amount accepts at most two decimals); an amount above the
 * credit is refused as a whole; removing credit fires no hook; the credit log
 * keeps the description sent. The module never adds credit on its own.
 */
final class ClientCredit
{
    /** @return array{creditCents:int,currency:string}|null */
    public static function read(int $clientId): ?array
    {
        if ($clientId <= 0 || !function_exists('localAPI')) {
            return null;
        }
        try {
            $result = localAPI('GetClientsDetails', ['clientid' => $clientId, 'stats' => false]);
        } catch (\Throwable) {
            return null;
        }
        if (($result['result'] ?? '') !== 'success') {
            return null;
        }
        $client = is_array($result['client'] ?? null) ? $result['client'] : $result;
        $cents = self::toCents($client['credit'] ?? null);
        $currency = strtoupper(trim((string) ($client['currency_code'] ?? '')));
        if ($cents === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return null;
        }
        return ['creditCents' => $cents, 'currency' => $currency];
    }

    /**
     * Cents already removed for a settlement, found in the credit log; `null`
     * when the log has no line for it. Only for the recovery of a debit that
     * stopped between AddCredit and the local record (a local `debiting`
     * row): the full settlement uuid in the description identifies it. The
     * short reference alone (lines written before the uuid was added) is
     * matched only on lines without a uuid, dated from `$since` on, because
     * eight characters repeat across a year of hourly settlements.
     */
    public static function removedFor(int $clientId, string $reference, string $settlementUuid, ?string $since): ?int
    {
        if ($clientId <= 0 || preg_match('/^[A-Za-z0-9]{6,16}$/', $reference) !== 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $settlementUuid) !== 1
            || !class_exists(Capsule::class)) {
            return null;
        }
        $sum = static function (iterable $rows, callable $accept): ?int {
            $removed = null;
            foreach ($rows as $row) {
                $amount = (string) ($row->amount ?? '');
                $cents = self::toCents(ltrim($amount, '-'));
                if ($cents !== null && (float) $amount < 0 && $accept($row)) {
                    $removed = ($removed ?? 0) + $cents;
                }
            }
            return $removed;
        };
        $removed = $sum(Capsule::table('tblcredit')->where('clientid', $clientId)
            ->where('description', 'like', '%' . $settlementUuid . '%')->get(['amount', 'description']),
            static fn (object $row): bool => str_contains((string) ($row->description ?? ''), $settlementUuid));
        if ($removed !== null || $since === null) {
            return $removed;
        }
        $legacy = '/ref\. ' . preg_quote($reference, '/') . '(?![A-Za-z0-9]| \()/';
        return $sum(Capsule::table('tblcredit')->where('clientid', $clientId)
            ->where('description', 'like', '%' . self::marker($reference) . '%')->get(['amount', 'description', 'date']),
            static fn (object $row): bool => preg_match($legacy, (string) ($row->description ?? '')) === 1
                && substr((string) ($row->date ?? ''), 0, 10) >= $since);
    }

    /**
     * Removes cents from the credit; returns the new credit in cents, or
     * `null` when WHMCS refused (above the credit, for example).
     */
    public static function remove(int $clientId, int $cents, string $description): ?int
    {
        if ($clientId <= 0 || $cents <= 0 || !function_exists('localAPI')) {
            return null;
        }
        try {
            $result = localAPI('AddCredit', [
                'clientid' => $clientId,
                'description' => $description,
                'amount' => self::amount($cents),
                'type' => 'remove',
            ]);
        } catch (\Throwable) {
            return null;
        }
        if (($result['result'] ?? '') !== 'success') {
            return null;
        }
        $balance = self::toCents($result['newbalance'] ?? null);
        if ($balance !== null) {
            return $balance;
        }
        $after = self::read($clientId);
        return $after === null ? null : $after['creditCents'];
    }

    /**
     * Text placed in every debit description: the reference the customer
     * sees at BladeCP and the settlement uuid the log search looks for.
     */
    public static function marker(string $reference, string $settlementUuid = ''): string
    {
        return 'ref. ' . $reference . ($settlementUuid !== '' ? ' (' . $settlementUuid . ')' : '');
    }

    /** Exact two-decimal amount for WHMCS, without floating point. */
    public static function amount(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "90.10", "90.1", 90.1 or "1,234.56" to integer cents, without floats. */
    public static function toCents(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_float($value)) {
            $value = number_format($value, 2, '.', '');
        }
        if (!is_string($value)) {
            return null;
        }
        $value = str_replace(',', '', trim($value));
        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,}))?$/', $value, $match) !== 1) {
            return null;
        }
        $fraction = substr(str_pad($match[3] ?? '', 2, '0'), 0, 2);
        $cents = (int) $match[2] * 100 + (int) $fraction;
        return $match[1] === '-' ? -$cents : $cents;
    }

    /**
     * The WHMCS "Add Funds" settings the partner controls.
     *
     * @return array{enabled:bool,minimumCents:?int,maximumCents:?int,maximumBalanceCents:?int,requireActiveOrder:bool}
     */
    public static function addFundsSettings(): array
    {
        $setting = static function (string $name): string {
            try {
                if (class_exists(\WHMCS\Config\Setting::class)) {
                    return trim((string) \WHMCS\Config\Setting::getValue($name));
                }
                return trim((string) Capsule::table('tblconfiguration')->where('setting', $name)->value('value'));
            } catch (\Throwable) {
                return '';
            }
        };
        $flag = static fn (string $value): bool => in_array(strtolower($value), ['on', '1', 'yes', 'true'], true);
        $money = static fn (string $value): ?int => $value === '' ? null : self::toCents($value);
        return [
            'enabled' => $flag($setting('AddFundsEnabled')),
            'minimumCents' => $money($setting('AddFundsMinimum')),
            'maximumCents' => $money($setting('AddFundsMaximum')),
            'maximumBalanceCents' => $money($setting('AddFundsMaximumBalance')),
            'requireActiveOrder' => $flag($setting('AddFundsRequireOrder')),
        ];
    }

    /** Native "Add Funds" page of this WHMCS, https only; `null` otherwise. */
    public static function addFundsUrl(): ?string
    {
        $system = self::systemUrl();
        return $system === null ? null : $system . '/clientarea.php?action=addfunds';
    }

    /** The WHMCS System URL without the trailing slash, only over HTTPS. */
    public static function systemUrl(): ?string
    {
        $system = '';
        try {
            if (class_exists(\WHMCS\Config\Setting::class)) {
                $system = trim((string) \WHMCS\Config\Setting::getValue('SystemURL'));
            }
        } catch (\Throwable) {
        }
        if ($system === '') {
            $system = trim((string) ($GLOBALS['CONFIG']['SystemURL'] ?? ''));
        }
        if (!str_starts_with(strtolower($system), 'https://')) {
            return null;
        }
        return rtrim($system, '/');
    }
}
