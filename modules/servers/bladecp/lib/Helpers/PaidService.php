<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Helpers;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Tells whether the WHMCS order that created a service was already paid.
 *
 * Proof required: the service's own order, its invoice marked Paid for the
 * same client, and an invoice item tied to this service. Anything missing or
 * unreadable counts as not paid.
 */
final class PaidService
{
    public static function isPaid(int $serviceId): bool
    {
        if ($serviceId <= 0 || !class_exists(\WHMCS\Database\Capsule::class)) {
            return false;
        }
        try {
            $schema = \WHMCS\Database\Capsule::schema();
            foreach (['tblhosting', 'tblorders', 'tblinvoices', 'tblinvoiceitems'] as $table) {
                if (!$schema->hasTable($table)) {
                    return false;
                }
            }
            $service = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $serviceId)->first();
            $orderId = (int) ($service->orderid ?? 0);
            if ($service === null || $orderId <= 0) {
                return false;
            }
            $order = \WHMCS\Database\Capsule::table('tblorders')->where('id', $orderId)->first();
            $invoiceId = (int) ($order->invoiceid ?? 0);
            if ($invoiceId <= 0) {
                return false;
            }
            $invoice = \WHMCS\Database\Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
            if ($invoice === null || strcasecmp(trim((string) ($invoice->status ?? '')), 'Paid') !== 0) {
                return false;
            }
            if (isset($invoice->userid) && (int) $invoice->userid !== (int) ($service->userid ?? 0)) {
                return false;
            }
            return \WHMCS\Database\Capsule::table('tblinvoiceitems')
                ->where('invoiceid', $invoiceId)
                ->where('relid', $serviceId)
                ->where('type', 'Hosting')
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
