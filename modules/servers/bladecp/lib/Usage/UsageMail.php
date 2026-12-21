<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Helpers\ClientText;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Money and price notices to the partner's customer: low credit, machines
 * hibernated for lack of credit, price change. They leave only through
 * WHMCS, in the customer's language: the partner's own template when it
 * exists (TEMPLATES), the module's default message otherwise.
 */
final class UsageMail
{
    public const LOW = 'low';
    public const EXHAUSTED = 'exhausted';
    public const PRICE = 'price';

    /**
     * Product/Service email templates a partner may create in WHMCS to send
     * these notices with its own layout. When one exists (enabled), the module
     * sends it for the customer's service with the merge fields of vars();
     * otherwise it sends its own default message.
     */
    public const TEMPLATES = [
        self::LOW => 'BladeCP Usage Credit Low',
        self::EXHAUSTED => 'BladeCP Usage Machines Hibernated',
        self::PRICE => 'BladeCP Usage Price Change',
    ];

    /**
     * @param array<string,scalar> $replace placeholders of the default message
     * @param array<string,mixed> $vars merge fields, see vars()
     */
    public static function send(int $clientId, string $kind, array $replace = [], array $vars = [], int $serviceId = 0): bool
    {
        if ($clientId <= 0 || !isset(self::TEMPLATES[$kind]) || !function_exists('localAPI')) {
            return false;
        }
        $customvars = base64_encode(serialize($vars));
        $template = $serviceId > 0 ? self::partnerTemplate($kind) : null;
        if ($template !== null) {
            $request = ['messagename' => $template, 'id' => $serviceId, 'customvars' => $customvars];
        } else {
            $message = self::compose($clientId, $kind, $replace);
            $request = [
                'customtype' => 'general',
                'customsubject' => $message['subject'],
                'custommessage' => $message['html'],
                'id' => $clientId,
                'customvars' => $customvars,
            ];
        }
        try {
            $result = localAPI('SendEmail', $request);
        } catch (\Throwable) {
            return false;
        }
        return ($result['result'] ?? '') === 'success';
    }

    /**
     * Merge fields of the three notices. Money already formatted in the
     * customer's currency and language; links absolute or empty.
     *
     * @param list<array{subject:string,effective_from:string}> $changes
     * @return array<string,mixed>
     */
    public static function vars(
        int $serviceId,
        string $available = '',
        string $hoursLeft = '',
        string $hibernatedMachines = '',
        array $changes = [],
        string $effectiveFrom = ''
    ): array {
        $system = ClientCredit::systemUrl();
        return [
            'usage_available' => $available,
            'usage_hours_left' => $hoursLeft,
            'usage_hibernated_machines' => $hibernatedMachines,
            'usage_changes' => $changes,
            'usage_effective_from' => $effectiveFrom,
            'usage_addfunds_url' => ClientCredit::addFundsUrl() ?? '',
            'usage_panel_url' => $system !== null && $serviceId > 0
                ? $system . '/clientarea.php?action=productdetails&id=' . $serviceId . '&dosinglesignon=1'
                : '',
        ];
    }

    /** The customer's live usage service the notice is about: the preferred capability first. */
    public static function serviceFor(int $clientId, int $serverId, array $capabilities = ['gpu', 'ai']): int
    {
        try {
            $rows = Capsule::table(UsageStore::SERVICES)
                ->where('client_id', $clientId)
                ->where('server_id', $serverId)
                ->get(['service_id', 'capability', 'state']);
        } catch (\Throwable) {
            return 0;
        }
        foreach ($capabilities as $capability) {
            foreach ($rows as $row) {
                if ((string) $row->capability === $capability && in_array((string) $row->state, ['active', 'suspended'], true)) {
                    return (int) $row->service_id;
                }
            }
        }
        return 0;
    }

    private static function partnerTemplate(string $kind): ?string
    {
        $name = self::TEMPLATES[$kind];
        try {
            // The base row has no language; WHMCS picks the translation itself.
            $rows = Capsule::table('tblemailtemplates')->where('name', $name)->where('type', 'product')->get(['language', 'disabled']);
        } catch (\Throwable) {
            return null;
        }
        foreach ($rows as $row) {
            if (trim((string) ($row->language ?? '')) === '') {
                return empty($row->disabled) ? $name : null;
            }
        }
        return null;
    }

    /**
     * @param array<string,scalar> $replace
     * @return array{subject:string,html:string,locale:string}
     */
    public static function compose(int $clientId, string $kind, array $replace = []): array
    {
        $locale = UsageText::clientLocale($clientId);
        $name = '';
        try {
            $name = trim((string) Capsule::table('tblclients')->where('id', $clientId)->value('firstname'));
        } catch (\Throwable) {
        }
        $t = static fn (string $key, array $values = []): string => ClientText::get($key, $values, $locale);
        $h = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $html = ($name !== '' ? '<p>' . $h($t('usage_mail_greeting', ['name' => $name])) . '</p>' : '')
            . '<p>' . $h($t('usage_mail_' . $kind . '_body', $replace)) . '</p>';
        $url = ClientCredit::addFundsUrl();
        if ($url !== null && $kind !== self::PRICE) {
            $html .= '<p><a href="' . $h($url) . '">' . $h($t('usage_add_funds')) . '</a></p>';
        }
        return ['subject' => $t('usage_mail_' . $kind . '_subject'), 'html' => $html, 'locale' => $locale];
    }
}
