<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Helpers\ClientLocale;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Customer-facing money and period text of the usage products. */
final class UsageText
{
    private const SYMBOLS = ['BRL' => 'R$', 'USD' => 'US$', 'EUR' => '€'];

    /** Language of a WHMCS client (profile first, then the installation). */
    public static function clientLocale(int $clientId): string
    {
        try {
            $language = Capsule::table('tblclients')->where('id', $clientId)->value('language');
            if (is_string($language) && trim($language) !== '') {
                return ClientLocale::normalize($language);
            }
        } catch (\Throwable) {
        }
        $default = $GLOBALS['CONFIG']['Language'] ?? 'english';
        return ClientLocale::normalize(is_string($default) ? $default : 'english');
    }

    /**
     * Credit log description of one settlement, for example
     * "GPU e IA 09/12 17h às 18h UTC, ref. 1a2b3c4d". It always carries the
     * reference, which is how a later run finds a debit already made.
     */
    public static function debitDescription(string $locale, string $hourStart, string $hourEnd, string $reference, string $settlementUuid = ''): string
    {
        $locale = ClientLocale::normalize($locale);
        $start = strtotime($hourStart);
        $end = strtotime($hourEnd);
        if ($start === false) {
            $start = time();
        }
        if ($end === false) {
            $end = $start + 3600;
        }
        [$date, $from, $to] = match ($locale) {
            'pt-BR', 'es' => [gmdate('d/m', $start), gmdate('G', $start) . 'h', gmdate('G', $end) . 'h'],
            default => [gmdate('m/d', $start), gmdate('H:i', $start), gmdate('H:i', $end)],
        };
        return ClientText::get('usage_debit_description', [
            'date' => $date,
            'from' => $from,
            'to' => $to,
            'reference' => ClientCredit::marker($reference, $settlementUuid),
        ], $locale);
    }

    /** Micros of a currency for display, two decimals, truncated toward zero. */
    public static function money(int $micros, string $currency, string $locale): string
    {
        $locale = ClientLocale::normalize($locale);
        $cents = intdiv($micros, 10000);
        $negative = $cents < 0;
        $cents = abs($cents);
        $thousands = $locale === 'en' ? ',' : '.';
        $decimal = $locale === 'en' ? '.' : ',';
        $value = number_format(intdiv($cents, 100), 0, '', $thousands) . $decimal . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
        $symbol = self::SYMBOLS[strtoupper($currency)] ?? strtoupper($currency);
        return ($negative ? '-' : '') . $symbol . ' ' . $value;
    }

    /** Integer cents for display. */
    public static function cents(int $cents, string $currency, string $locale): string
    {
        return self::money($cents * 10000, $currency, $locale);
    }

    /** "50.00" or "50,00" typed by an administrator to micros; `null` when invalid. */
    public static function microsFromInput(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = str_replace(' ', '', $value);
        if (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/', $value) === 1 || preg_match('/^\d+,\d{1,2}$/', $value) === 1) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        }
        $cents = ClientCredit::toCents(str_replace(',', '', $value));
        return $cents === null || $cents < 0 ? null : $cents * 10000;
    }
}
