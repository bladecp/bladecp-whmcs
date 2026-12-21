<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Local state of the GPU and AI usage accounts in this WHMCS.
 *
 * - services: one row per WHMCS service of type gpu or ai;
 * - accounts: one row per usage account (one per WHMCS Client Account and
 *   BladeCP account), with the last ceiling report;
 * - debits: one row per settlement, unique by its uuid. It is the WHMCS side
 *   of the idempotent debit: a settlement is removed from the credit once.
 *
 * Nothing here holds a credential, a key or a customer email.
 */
final class UsageStore
{
    public const SERVICES = 'mod_bladecp_usage_services';
    public const ACCOUNTS = 'mod_bladecp_usage_accounts';
    public const DEBITS = 'mod_bladecp_usage_debits';

    /** Local service states. */
    public const PENDING_IDENTITY = 'pending_identity';
    public const LIVE_STATES = ['pending_identity', 'active', 'suspended', 'terminating', 'review'];

    /** Debit states, in order. */
    public const DEBITING = 'debiting';
    public const DEBITED = 'debited';
    public const CONFIRMED = 'confirmed';
    /** Needs a person: currency changed, conflict or unknown account. */
    public const REVIEW = 'review';

    private static bool $ready = false;

    public static function installSchema(): void
    {
        if (!class_exists(Capsule::class)) {
            return;
        }
        $schema = Capsule::schema();
        if (!$schema->hasTable(self::SERVICES)) {
            $schema->create(self::SERVICES, static function ($table): void {
                $table->integer('service_id')->primary();
                $table->integer('client_id')->index();
                $table->integer('server_id')->index();
                $table->string('capability', 8);
                $table->string('usage_account_uuid', 64)->nullable()->index();
                $table->string('state', 24);
                $table->string('last_error', 64)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
        if (!$schema->hasTable(self::ACCOUNTS)) {
            $schema->create(self::ACCOUNTS, static function ($table): void {
                $table->string('usage_account_uuid', 64)->primary();
                $table->integer('client_id')->index();
                $table->integer('server_id')->index();
                $table->string('currency', 3);
                $table->integer('reported_credit_cents')->nullable();
                $table->string('reported_read_at', 32)->nullable();
                $table->integer('reported_at')->nullable();
                $table->string('report_result', 32)->nullable();
                $table->string('ceiling_state', 16)->nullable();
                $table->integer('dirty')->default(0);
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
        if (!$schema->hasTable(self::DEBITS)) {
            $schema->create(self::DEBITS, static function ($table): void {
                $table->string('settlement_uuid', 64)->primary();
                $table->string('usage_account_uuid', 64)->index();
                $table->integer('client_id')->index();
                $table->integer('server_id')->index();
                $table->string('reference', 16);
                $table->string('currency', 3);
                $table->integer('amount_cents');
                $table->integer('applied_cents')->nullable();
                $table->integer('credit_after_cents')->nullable();
                $table->string('read_at', 32)->nullable();
                $table->string('state', 16)->index();
                $table->string('confirm_result', 32)->nullable();
                $table->string('last_error', 64)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
        self::$ready = true;
    }

    /** Creates the tables on first use, for installations not yet upgraded. */
    public static function ensure(): bool
    {
        if (self::$ready) {
            return true;
        }
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::SERVICES) || !$schema->hasTable(self::ACCOUNTS) || !$schema->hasTable(self::DEBITS)) {
                self::installSchema();
            }
            self::$ready = true;
        } catch (\Throwable) {
            return false;
        }
        return true;
    }

    /** Tests: forget the memo after switching database. */
    public static function reset(): void
    {
        self::$ready = false;
    }

    // ── services ──

    /** @return array<string,mixed>|null */
    public static function service(int $serviceId): ?array
    {
        if ($serviceId <= 0 || !self::ensure()) {
            return null;
        }
        $row = Capsule::table(self::SERVICES)->where('service_id', $serviceId)->first();
        return $row === null ? null : (array) $row;
    }

    public static function saveService(int $serviceId, int $clientId, int $serverId, string $capability, ?string $uuid, string $state, ?string $error = null): void
    {
        if ($serviceId <= 0 || !self::ensure()) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $values = [
            'client_id' => $clientId,
            'server_id' => $serverId,
            'capability' => $capability,
            'usage_account_uuid' => $uuid,
            'state' => $state,
            'last_error' => $error,
            'updated_at' => $now,
        ];
        $query = Capsule::table(self::SERVICES)->where('service_id', $serviceId);
        if ($query->exists()) {
            $query->update($values);
        } else {
            Capsule::table(self::SERVICES)->insert($values + ['service_id' => $serviceId, 'created_at' => $now]);
        }
    }

    public static function setServiceState(int $serviceId, string $state, ?string $error = null): void
    {
        if ($serviceId <= 0 || !self::ensure()) {
            return;
        }
        Capsule::table(self::SERVICES)->where('service_id', $serviceId)
            ->update(['state' => $state, 'last_error' => $error, 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    /** Another live service of the same capability for the same client. */
    public static function liveCapabilityService(int $clientId, string $capability, int $exceptServiceId = 0): ?int
    {
        if ($clientId <= 0 || !self::ensure()) {
            return null;
        }
        $id = Capsule::table(self::SERVICES)
            ->where('client_id', $clientId)
            ->where('capability', $capability)
            ->where('service_id', '!=', $exceptServiceId)
            ->whereIn('state', self::LIVE_STATES)
            ->value('service_id');
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /** @return list<array<string,mixed>> */
    public static function servicesForAccount(string $uuid): array
    {
        if ($uuid === '' || !self::ensure()) {
            return [];
        }
        $rows = [];
        foreach (Capsule::table(self::SERVICES)->where('usage_account_uuid', $uuid)->get() as $row) {
            $rows[] = (array) $row;
        }
        return $rows;
    }

    /** @return list<int> servers with a live usage service */
    public static function serverIds(): array
    {
        if (!self::ensure()) {
            return [];
        }
        $ids = [];
        foreach (Capsule::table(self::SERVICES)->whereIn('state', self::LIVE_STATES)->get(['server_id']) as $row) {
            $id = (int) ($row->server_id ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        ksort($ids);
        return array_values($ids);
    }

    /** @return list<int> clients with a live usage service on a server */
    public static function clientIds(int $serverId): array
    {
        if (!self::ensure()) {
            return [];
        }
        $ids = [];
        foreach (Capsule::table(self::SERVICES)->where('server_id', $serverId)->whereIn('state', self::LIVE_STATES)->get(['client_id']) as $row) {
            $ids[(int) $row->client_id] = (int) $row->client_id;
        }
        return array_values($ids);
    }

    // ── accounts ──

    /** @return array<string,mixed>|null */
    public static function account(string $uuid): ?array
    {
        if ($uuid === '' || !self::ensure()) {
            return null;
        }
        $row = Capsule::table(self::ACCOUNTS)->where('usage_account_uuid', $uuid)->first();
        return $row === null ? null : (array) $row;
    }

    public static function saveAccount(string $uuid, int $clientId, int $serverId, string $currency): void
    {
        if ($uuid === '' || !self::ensure()) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $query = Capsule::table(self::ACCOUNTS)->where('usage_account_uuid', $uuid);
        if ($query->exists()) {
            $query->update(['client_id' => $clientId, 'server_id' => $serverId, 'currency' => $currency, 'updated_at' => $now]);
        } else {
            Capsule::table(self::ACCOUNTS)->insert([
                'usage_account_uuid' => $uuid, 'client_id' => $clientId, 'server_id' => $serverId,
                'currency' => $currency, 'dirty' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Live usage accounts on a server: the ones with a live service.
     *
     * @return list<array<string,mixed>>
     */
    public static function liveAccounts(int $serverId, ?int $clientId = null): array
    {
        if (!self::ensure()) {
            return [];
        }
        $uuids = [];
        $query = Capsule::table(self::SERVICES)->where('server_id', $serverId)->whereIn('state', ['active', 'suspended', 'terminating']);
        if ($clientId !== null) {
            $query->where('client_id', $clientId);
        }
        foreach ($query->get(['usage_account_uuid']) as $row) {
            $uuid = trim((string) ($row->usage_account_uuid ?? ''));
            if ($uuid !== '') {
                $uuids[$uuid] = true;
            }
        }
        $accounts = [];
        foreach (array_keys($uuids) as $uuid) {
            $account = self::account($uuid);
            if ($account !== null) {
                $accounts[] = $account;
            }
        }
        return $accounts;
    }

    public static function markReported(string $uuid, ?int $creditCents, string $readAt, string $result, ?string $state = null): void
    {
        if ($uuid === '' || !self::ensure()) {
            return;
        }
        $values = ['report_result' => $result, 'reported_at' => time(), 'dirty' => 0, 'updated_at' => gmdate('Y-m-d H:i:s')];
        if ($creditCents !== null) {
            $values['reported_credit_cents'] = $creditCents;
            $values['reported_read_at'] = $readAt;
        }
        if ($state !== null) {
            $values['ceiling_state'] = $state;
        }
        Capsule::table(self::ACCOUNTS)->where('usage_account_uuid', $uuid)->update($values);
    }

    public static function setCeilingState(string $uuid, string $state): void
    {
        if ($uuid === '' || !self::ensure()) {
            return;
        }
        Capsule::table(self::ACCOUNTS)->where('usage_account_uuid', $uuid)->update(['ceiling_state' => $state, 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    /** The credit of this client may have changed: report on the next run. */
    public static function markClientDirty(int $clientId): void
    {
        if ($clientId <= 0 || !self::ensure()) {
            return;
        }
        Capsule::table(self::ACCOUNTS)->where('client_id', $clientId)->update(['dirty' => 1]);
    }

    // ── debits ──

    /** @return array<string,mixed>|null */
    public static function debit(string $settlementUuid): ?array
    {
        if ($settlementUuid === '' || !self::ensure()) {
            return null;
        }
        $row = Capsule::table(self::DEBITS)->where('settlement_uuid', $settlementUuid)->first();
        return $row === null ? null : (array) $row;
    }

    /** @param array<string,mixed> $values */
    public static function saveDebit(string $settlementUuid, array $values): void
    {
        if ($settlementUuid === '' || !self::ensure()) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $values['updated_at'] = $now;
        $query = Capsule::table(self::DEBITS)->where('settlement_uuid', $settlementUuid);
        if ($query->exists()) {
            $query->update($values);
        } else {
            Capsule::table(self::DEBITS)->insert($values + ['settlement_uuid' => $settlementUuid, 'created_at' => $now]);
        }
    }

    /** Debits removed from the credit and not yet confirmed to BladeCP. */
    public static function unconfirmedDebits(int $clientId): int
    {
        if ($clientId <= 0 || !self::ensure()) {
            return 0;
        }
        return (int) Capsule::table(self::DEBITS)->where('client_id', $clientId)
            ->whereIn('state', [self::DEBITING, self::DEBITED])->count();
    }

    /**
     * Debit rows of a server in one state, optionally of one client.
     *
     * @return list<array<string,mixed>>
     */
    public static function debitsInState(int $serverId, string $state, ?int $clientId = null): array
    {
        if ($serverId <= 0 || !self::ensure()) {
            return [];
        }
        $query = Capsule::table(self::DEBITS)->where('server_id', $serverId)->where('state', $state);
        if ($clientId !== null) {
            $query->where('client_id', $clientId);
        }
        $rows = [];
        foreach ($query->get() as $row) {
            $rows[] = (array) $row;
        }
        return $rows;
    }

    /**
     * Every usage account of a server, live or not (a final settlement may
     * arrive after the last service closed).
     *
     * @return list<string>
     */
    public static function accountUuids(int $serverId): array
    {
        if ($serverId <= 0 || !self::ensure()) {
            return [];
        }
        $uuids = [];
        foreach (Capsule::table(self::ACCOUNTS)->where('server_id', $serverId)->get(['usage_account_uuid']) as $row) {
            $uuid = trim((string) ($row->usage_account_uuid ?? ''));
            if ($uuid !== '') {
                $uuids[$uuid] = true;
            }
        }
        return array_keys($uuids);
    }

    /** @return array{unconfirmed:int,review:int,lastConfirmedAt:string} */
    public static function debitSummary(int $serverId): array
    {
        if (!self::ensure()) {
            return ['unconfirmed' => 0, 'review' => 0, 'lastConfirmedAt' => ''];
        }
        $last = Capsule::table(self::DEBITS)->where('server_id', $serverId)->where('state', self::CONFIRMED)->max('updated_at');
        return [
            'unconfirmed' => (int) Capsule::table(self::DEBITS)->where('server_id', $serverId)->whereIn('state', [self::DEBITING, self::DEBITED])->count(),
            'review' => (int) Capsule::table(self::DEBITS)->where('server_id', $serverId)->where('state', self::REVIEW)->count(),
            'lastConfirmedAt' => is_string($last) ? $last : '',
        ];
    }

    public static function lastReportAt(int $serverId): int
    {
        if (!self::ensure()) {
            return 0;
        }
        return (int) Capsule::table(self::ACCOUNTS)->where('server_id', $serverId)->max('reported_at');
    }
}
