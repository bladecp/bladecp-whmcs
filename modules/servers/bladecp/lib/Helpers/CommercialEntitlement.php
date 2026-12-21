<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Helpers;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Decides whether a WHMCS service may be delivered: the one commercial
 * decision every activation, sign-in and resume path asks.
 *
 * WHMCS can mark a service Active before its first invoice is paid: a
 * product set up on order, a manual status change, an import. The service
 * status is therefore never proof of payment. A product that costs money is
 * delivered only on evidence read from WHMCS itself, in this order:
 *
 * 1. a free product needs no payment, and an administrator's recorded
 *    authorization is an explicit exception. A free billing cycle needs no
 *    payment either, unless a change into the current product is still owed;
 * 2. when the service's own order has an invoice, that first purchase
 *    decides: it must be Paid, of the same client, with an item for this
 *    service. Paid covers a gateway, the credit balance or a full discount.
 *    While it is open, nothing else counts: a paid upgrade or renewal does
 *    not stand in for the first purchase;
 * 3. the latest package change into the current product decides next: paid
 *    entitles it, still owed denies it, even after a paid first purchase of
 *    another product or a zero total order of a free one;
 * 4. without an order invoice, or when it was cancelled or refunded, a paid
 *    renewal of this service, or an order of the same client with no
 *    invoice and a zero total.
 *
 * A later unpaid renewal does not undo a paid service: overdue suspension is
 * the WHMCS billing policy, and a suspended service is refused by its status.
 * Anything missing or unreadable is not entitled.
 */
final class CommercialEntitlement
{
    public const TABLE = 'mod_bladecp_commercial_authorizations';

    public const FREE_PRODUCT = 'free_product';
    public const FREE_CYCLE = 'free_cycle';
    public const PAID_INVOICE = 'paid_invoice';
    public const PAID_RENEWAL = 'paid_renewal';
    public const PAID_UPGRADE = 'paid_upgrade';
    public const ZERO_TOTAL_ORDER = 'zero_total_order';
    public const ADMIN_AUTHORIZATION = 'admin_authorization';
    public const AWAITING_PAYMENT = 'awaiting_payment';
    public const UNVERIFIABLE = 'unverifiable';

    /** Reasons that rest on money actually received or owed nothing. */
    private const PAID_REASONS = [self::PAID_INVOICE, self::PAID_RENEWAL, self::PAID_UPGRADE];

    /** Invoice states in which the first purchase is still owed. */
    private const OPEN_INVOICE = ['unpaid', 'payment pending', 'draft'];

    /** @return array{allowed:bool,reason:string,paid:bool} */
    public static function forService(int $serviceId): array
    {
        if ($serviceId <= 0 || !class_exists(Capsule::class)) {
            return self::deny(self::UNVERIFIABLE);
        }
        try {
            $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
            if (!is_object($service) || (int) ($service->id ?? 0) !== $serviceId) {
                return self::deny(self::UNVERIFIABLE);
            }
            $clientId = (int) ($service->userid ?? 0);
            $productId = (int) ($service->packageid ?? 0);
            $product = $productId > 0 ? Capsule::table('tblproducts')->where('id', $productId)->first() : null;
            if ($clientId <= 0 || !is_object($product) || (int) ($product->id ?? 0) !== $productId) {
                return self::deny(self::UNVERIFIABLE);
            }
            if (strtolower(trim((string) ($product->paytype ?? ''))) === 'free') {
                return self::allow(self::FREE_PRODUCT);
            }
            if (self::authorization($serviceId) !== null) {
                return self::allow(self::ADMIN_AUTHORIZATION);
            }
            // A service that started on a free plan keeps its free cycle until
            // the change is paid, so a change still owed is read before it.
            $upgrade = self::upgradeIntoProduct($serviceId, $clientId, $productId);
            if ($upgrade === 'open') {
                return self::deny(self::AWAITING_PAYMENT);
            }
            if (in_array(strtolower(trim((string) ($service->billingcycle ?? ''))), ['free account', 'free'], true)) {
                return self::allow(self::FREE_CYCLE);
            }
            $order = self::order((int) ($service->orderid ?? 0), $clientId);
            $firstPurchase = $order === null ? null : self::orderInvoice($order, $serviceId, $clientId);
            if ($firstPurchase === 'open') {
                return self::deny(self::AWAITING_PAYMENT);
            }
            if ($upgrade === 'paid') {
                return self::allow(self::PAID_UPGRADE);
            }
            if ($firstPurchase === 'paid') {
                return self::allow(self::PAID_INVOICE);
            }
            if (self::hasPaidRenewal($serviceId, $clientId)) {
                return self::allow(self::PAID_RENEWAL);
            }
            if ($order !== null && self::zeroTotalOrder($order)) {
                return self::allow(self::ZERO_TOTAL_ORDER);
            }
            return self::deny(self::AWAITING_PAYMENT);
        } catch (\Throwable) {
            return self::deny(self::UNVERIFIABLE);
        }
    }

    public static function allows(int $serviceId): bool
    {
        return self::forService($serviceId)['allowed'];
    }

    /**
     * The administrator's recorded exception for this service, if any.
     *
     * @return array{adminId:int,createdAt:string}|null
     */
    public static function authorization(int $serviceId): ?array
    {
        if ($serviceId <= 0 || !class_exists(Capsule::class)) {
            return null;
        }
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                return null;
            }
            $row = Capsule::table(self::TABLE)->where('service_id', $serviceId)->first();
            $adminId = (int) ($row->admin_id ?? 0);
            if (!is_object($row) || $adminId <= 0) {
                return null;
            }
            return ['adminId' => $adminId, 'createdAt' => (string) ($row->created_at ?? '')];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Records an administrator's decision to deliver this service without
     * payment. Only an administrator action calls this; the module table is
     * never reachable from the client area or an order form.
     */
    public static function authorize(int $serviceId, int $adminId): bool
    {
        if ($serviceId <= 0 || $adminId <= 0 || !self::installSchema()) {
            return false;
        }
        try {
            if (!Capsule::table('tblhosting')->where('id', $serviceId)->exists()) {
                return false;
            }
            $now = date('Y-m-d H:i:s');
            $existing = Capsule::table(self::TABLE)->where('service_id', $serviceId)->first();
            if (is_object($existing)) {
                Capsule::table(self::TABLE)->where('service_id', $serviceId)
                    ->update(['admin_id' => $adminId, 'created_at' => $now]);
            } else {
                Capsule::table(self::TABLE)->insert([
                    'service_id' => $serviceId,
                    'admin_id' => $adminId,
                    'created_at' => $now,
                ]);
            }
            self::log('BladeCP: service #' . $serviceId . ' authorized for delivery without payment by admin #' . $adminId . '.');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function revoke(int $serviceId, int $adminId): bool
    {
        if ($serviceId <= 0 || $adminId <= 0 || !class_exists(Capsule::class)) {
            return false;
        }
        try {
            if (Capsule::schema()->hasTable(self::TABLE)) {
                Capsule::table(self::TABLE)->where('service_id', $serviceId)->delete();
            }
            self::log('BladeCP: authorization without payment removed from service #' . $serviceId . ' by admin #' . $adminId . '.');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function installSchema(): bool
    {
        if (!class_exists(Capsule::class)) {
            return false;
        }
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, static function ($table): void {
                    $table->increments('id');
                    $table->integer('service_id')->unsigned();
                    $table->integer('admin_id')->unsigned();
                    $table->timestamp('created_at')->nullable();
                    $table->unique(['service_id'], 'bladecp_commercial_authorization_service_unique');
                });
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The service's own order, of the same client, unless WHMCS marked it fraud or cancelled. */
    private static function order(int $orderId, int $clientId): ?object
    {
        if ($orderId <= 0) {
            return null;
        }
        $order = Capsule::table('tblorders')->where('id', $orderId)->first();
        if (!is_object($order) || (int) ($order->id ?? 0) !== $orderId) {
            return null;
        }
        if (isset($order->userid) && (int) $order->userid !== $clientId) {
            return null;
        }
        return in_array(strtolower(trim((string) ($order->status ?? ''))), ['fraud', 'cancelled'], true) ? null : $order;
    }

    /**
     * The first purchase: 'paid' when the order's invoice is Paid, of this
     * client, with this service on it; 'open' while it is still owed; null
     * when the order has no usable invoice (none, cancelled or refunded).
     */
    private static function orderInvoice(object $order, int $serviceId, int $clientId): ?string
    {
        $invoiceId = (int) ($order->invoiceid ?? 0);
        if ($invoiceId <= 0) {
            return null;
        }
        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        if (!is_object($invoice) || (int) ($invoice->userid ?? 0) !== $clientId) {
            return null;
        }
        $status = strtolower(trim((string) ($invoice->status ?? '')));
        if (in_array($status, self::OPEN_INVOICE, true)) {
            return 'open';
        }
        if ($status !== 'paid') {
            return null;
        }
        $onInvoice = Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)
            ->where('type', 'Hosting')->where('relid', $serviceId)->exists();
        // A paid order invoice without this service does not prove it.
        return $onInvoice ? 'paid' : null;
    }

    /** A Paid invoice of the same client billing this service (a renewal). */
    private static function hasPaidRenewal(int $serviceId, int $clientId): bool
    {
        $invoiceIds = [];
        foreach (Capsule::table('tblinvoiceitems')->where('type', 'Hosting')->where('relid', $serviceId)->get(['invoiceid']) as $item) {
            $invoiceId = (int) ($item->invoiceid ?? 0);
            if ($invoiceId > 0) {
                $invoiceIds[$invoiceId] = $invoiceId;
            }
        }
        if ($invoiceIds === []) {
            return false;
        }
        foreach (Capsule::table('tblinvoices')->whereIn('id', array_values($invoiceIds))->get(['id', 'userid', 'status']) as $invoice) {
            if ((int) ($invoice->userid ?? 0) === $clientId
                && strcasecmp(trim((string) ($invoice->status ?? '')), 'Paid') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The latest package change of this client into the product the service
     * is on now: 'paid' when WHMCS marked it paid or the invoice of its order
     * is Paid, 'open' while it is owed, null when the current product did not
     * come from a package change. A billing cycle change keeps the product and
     * is not a change into it. WHMCS records no client (0) on a change made
     * through its API; the service id already ties such a row to this client.
     */
    private static function upgradeIntoProduct(int $serviceId, int $clientId, int $productId): ?string
    {
        if (!Capsule::schema()->hasTable('tblupgrades')) {
            return null;
        }
        $latest = null;
        foreach (Capsule::table('tblupgrades')->where('relid', $serviceId)->where('type', 'package')->get() as $upgrade) {
            $upgradeClient = (int) ($upgrade->userid ?? 0);
            if ($upgradeClient > 0 && $upgradeClient !== $clientId) {
                continue;
            }
            if (self::productOf($upgrade->newvalue ?? null) !== $productId
                || self::productOf($upgrade->originalvalue ?? null) === $productId) {
                continue;
            }
            if ($latest === null || (int) ($upgrade->id ?? 0) > (int) ($latest->id ?? 0)) {
                $latest = $upgrade;
            }
        }
        if ($latest === null) {
            return null;
        }
        return strtoupper(trim((string) ($latest->paid ?? ''))) === 'Y' || self::upgradeInvoicePaid($latest, $clientId)
            ? 'paid'
            : 'open';
    }

    /** The invoice of the package change's own order is Paid, of this client, with this change on it. */
    private static function upgradeInvoicePaid(object $upgrade, int $clientId): bool
    {
        $upgradeId = (int) ($upgrade->id ?? 0);
        $order = $upgradeId > 0 ? self::order((int) ($upgrade->orderid ?? 0), $clientId) : null;
        $invoiceId = (int) ($order->invoiceid ?? 0);
        if ($invoiceId <= 0) {
            return false;
        }
        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        return is_object($invoice) && (int) ($invoice->userid ?? 0) === $clientId
            && strcasecmp(trim((string) ($invoice->status ?? '')), 'Paid') === 0
            && Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)
                ->where('type', 'Upgrade')->where('relid', $upgradeId)->exists();
    }

    /** The product id of an upgrade value such as "12,monthly". */
    private static function productOf(mixed $value): ?int
    {
        $product = explode(',', trim((string) $value))[0];
        return ctype_digit($product) && (int) $product > 0 ? (int) $product : null;
    }

    /** An order with nothing to pay: no invoice and a zero total, such as a full discount. */
    private static function zeroTotalOrder(object $order): bool
    {
        if ((int) ($order->invoiceid ?? 0) > 0) {
            return false;
        }
        $amount = $order->amount ?? null;
        return is_numeric($amount) && abs((float) $amount) < 0.005;
    }

    /** @return array{allowed:bool,reason:string,paid:bool} */
    private static function allow(string $reason): array
    {
        return ['allowed' => true, 'reason' => $reason, 'paid' => in_array($reason, self::PAID_REASONS, true)];
    }

    /** @return array{allowed:bool,reason:string,paid:bool} */
    private static function deny(string $reason): array
    {
        return ['allowed' => false, 'reason' => $reason, 'paid' => false];
    }

    private static function log(string $message): void
    {
        try {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        } catch (\Throwable) {
            // The decision is stored even when the activity log is unavailable.
        }
    }
}
