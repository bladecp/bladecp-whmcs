<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Bladecp;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Helpers\CommercialEntitlement;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Delivers a paid Vibe service once its invoice is paid.
 *
 * Create refuses a paid plan before payment and leaves the service Pending.
 * A product set up on order is not created again by WHMCS when the invoice
 * is paid later, so the InvoicePaid hook runs Create here for the services of
 * that invoice. A product the administrator sets up manually (on acceptance
 * or never) keeps that policy: only "on order" and "on payment" are resumed.
 */
final class VibePaidActivation
{
    private const AUTOMATIC_SETUP = ['order', 'payment'];

    /** @return list<int> the services this invoice activated */
    public static function onInvoicePaid(int $invoiceId): array
    {
        if ($invoiceId <= 0 || !class_exists(Capsule::class) || !function_exists('localAPI')) {
            return [];
        }
        $activated = [];
        try {
            $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
            $clientId = (int) ($invoice->userid ?? 0);
            if (!is_object($invoice) || $clientId <= 0 || strcasecmp(trim((string) ($invoice->status ?? '')), 'Paid') !== 0) {
                return [];
            }
            $serviceIds = [];
            foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->where('type', 'Hosting')->get(['relid']) as $item) {
                $serviceId = (int) ($item->relid ?? 0);
                if ($serviceId > 0) {
                    $serviceIds[$serviceId] = $serviceId;
                }
            }
            foreach ($serviceIds as $serviceId) {
                if (!self::waitingForPayment($serviceId, $clientId)) {
                    continue;
                }
                try {
                    $result = localAPI('ModuleCreate', ['serviceid' => $serviceId]);
                } catch (\Throwable) {
                    $result = [];
                }
                if (($result['result'] ?? '') === 'success') {
                    $activated[] = $serviceId;
                    self::log('BladeCP: paid Vibe service #' . $serviceId . ' delivered after invoice #' . $invoiceId . ' was paid.');
                } else {
                    self::log('BladeCP: paid Vibe service #' . $serviceId . ' was not delivered after invoice #' . $invoiceId . ' was paid; run Create on the service.');
                }
            }
        } catch (\Throwable) {
            // A payment is never undone by this hook; an administrator can run Create.
        }
        return $activated;
    }

    private static function waitingForPayment(int $serviceId, int $clientId): bool
    {
        $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
        if (!is_object($service) || (int) ($service->userid ?? 0) !== $clientId
            || strcasecmp(trim((string) ($service->domainstatus ?? '')), 'Pending') !== 0) {
            return false;
        }
        $product = Capsule::table('tblproducts')->where('id', (int) ($service->packageid ?? 0))->first();
        if (!is_object($product) || (string) ($product->servertype ?? '') !== 'bladecp'
            || strtolower(trim((string) ($product->configoption1 ?? ''))) !== 'vibe'
            || !in_array(strtolower(trim((string) ($product->autosetup ?? ''))), self::AUTOMATIC_SETUP, true)) {
            return false;
        }
        return CommercialEntitlement::allows($serviceId);
    }

    private static function log(string $message): void
    {
        try {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        } catch (\Throwable) {
            // Delivery stands even when the activity log is unavailable.
        }
    }
}
