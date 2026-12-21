<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Removes from the customer's WHMCS credit what BladeCP says each closed
 * hour cost, and confirms it. This is the mandatory module algorithm of the
 * usage-account contract:
 *
 *  0. confirm again every local `debited` row (an answer may have been lost
 *     after BladeCP stored it, and the settlement is no longer pending);
 *  1. read the pending settlements;
 *  2. per settlement, under the client lock:
 *     - local `confirmed`: skip; local `debited`: confirm again;
 *     - read the credit C; applied = min(C, amountCents);
 *     - store `debiting`;
 *     - if applied > 0 and, for a local `debiting` row only, the credit log
 *       has no line with the settlement, remove it with AddCredit (two
 *       decimals, description with the reference and the settlement uuid);
 *       store `debited` with the new credit;
 *  3. confirm in batch; store `confirmed`.
 *
 * Never removes more than the credit (WHMCS refuses the whole amount),
 * never adds credit, never issues a usage invoice. A shortfall is reported
 * through `appliedCents` below `amountCents`; BladeCP owns the consequence.
 */
final class SettlementRunner
{
    /** Seconds to wait for a client held by a ceiling report or another run. */
    public static int $lockWait = 5;

    /** Settlements per page: the most the route returns. */
    public static int $pageSize = 500;

    /** @return array<string,int> */
    public static function run(float $deadline, ?int $onlyServerId = null): array
    {
        $totals = ['servers' => 0, 'pending' => 0, 'debited' => 0, 'confirmed' => 0, 'partial' => 0, 'skipped' => 0, 'failed' => 0];
        foreach (UsageStore::serverIds() as $serverId) {
            if ($onlyServerId !== null && $serverId !== $onlyServerId) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            $totals['servers']++;
            foreach (self::runServer($serverId, $deadline) as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }
        }
        return $totals;
    }

    /** @return array<string,int> */
    public static function runServer(int $serverId, float $deadline): array
    {
        $counts = ['pending' => 0, 'debited' => 0, 'confirmed' => 0, 'partial' => 0, 'skipped' => 0, 'failed' => 0];
        $api = CeilingReporter::api($serverId);
        if ($api === null) {
            $counts['failed']++;
            return $counts;
        }
        // A confirmation BladeCP stored whose answer was lost leaves the row
        // `debited` while the settlement is no longer pending there: every
        // `debited` row is confirmed again, whatever the pending list says.
        // BladeCP answers already_confirmed.
        $confirmations = [];
        foreach (UsageStore::debitsInState($serverId, UsageStore::DEBITED) as $row) {
            $confirmations[(string) $row['settlement_uuid']] = self::confirmation((string) $row['settlement_uuid'], (int) $row['applied_cents'], (int) $row['credit_after_cents'], (string) $row['read_at']);
        }
        try {
            $pending = self::pending($api, $serverId, $deadline);
        } catch (\Throwable $error) {
            $pending = [];
            $counts['failed']++;
            Logger::logCall('UsageSettlements', ['serverId' => $serverId], ['error' => UsageApi::errorCode($error) ?: 'request_failed']);
        }
        $counts['pending'] = count($pending);

        /** @var array<int,\Closure> $locks */
        $locks = [];
        try {
            foreach ($pending as $settlement) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                $item = self::normalize($settlement);
                if ($item === null) {
                    $counts['failed']++;
                    continue;
                }
                if (isset($confirmations[$item['uuid']])) {
                    continue;
                }
                $local = UsageStore::debit($item['uuid']);
                if ($local !== null && ($local['state'] === UsageStore::CONFIRMED
                    || ($local['state'] === UsageStore::REVIEW && ($local['confirm_result'] ?? null) !== null))) {
                    // Confirmed, or answered with a conflict a person must review.
                    $counts['skipped']++;
                    continue;
                }
                $clientId = $local !== null ? (int) $local['client_id'] : self::clientFor($item, $serverId);
                if ($clientId <= 0) {
                    self::review($item, 0, $serverId, 'unknown_account');
                    $counts['failed']++;
                    continue;
                }
                if (!isset($locks[$clientId])) {
                    $release = ClientLock::acquire($clientId, self::$lockWait);
                    if ($release === null) {
                        $counts['skipped']++;
                        continue;
                    }
                    $locks[$clientId] = $release;
                }
                // Read again under the lock: another run may have advanced it.
                $local = UsageStore::debit($item['uuid']);
                if ($local !== null && $local['state'] === UsageStore::CONFIRMED) {
                    $counts['skipped']++;
                    continue;
                }
                if ($local !== null && $local['state'] === UsageStore::DEBITED) {
                    $confirmations[$item['uuid']] = self::confirmation($item['uuid'], (int) $local['applied_cents'], (int) $local['credit_after_cents'], (string) $local['read_at']);
                    continue;
                }
                $debit = self::debit($item, $clientId, $serverId, $local);
                if ($debit === null) {
                    $counts['failed']++;
                    continue;
                }
                $counts['debited'] += $debit['applied'] > 0 ? 1 : 0;
                $confirmations[$item['uuid']] = self::confirmation($item['uuid'], $debit['applied'], $debit['creditAfter'], $debit['readAt']);
            }
            self::send($api, $serverId, $confirmations, $counts);
        } finally {
            foreach ($locks as $release) {
                $release();
            }
        }
        return $counts;
    }

    /**
     * Confirms again the `debited` rows of one client, for the ceiling report
     * that would otherwise wait for them. Call it holding the client lock.
     *
     * @return int rows of the client still unconfirmed
     */
    public static function confirmDebited(UsageApi $api, int $serverId, int $clientId): int
    {
        $confirmations = [];
        foreach (UsageStore::debitsInState($serverId, UsageStore::DEBITED, $clientId) as $row) {
            $confirmations[(string) $row['settlement_uuid']] = self::confirmation((string) $row['settlement_uuid'], (int) $row['applied_cents'], (int) $row['credit_after_cents'], (string) $row['read_at']);
        }
        if ($confirmations !== []) {
            $counts = ['confirmed' => 0, 'partial' => 0, 'failed' => 0];
            self::send($api, $serverId, $confirmations, $counts);
        }
        return UsageStore::unconfirmedDebits($clientId);
    }

    /**
     * The pending settlements, oldest first. BladeCP has no cursor: a full
     * page may be held by settlements waiting for a person here (unknown
     * account, other currency) and hide the new ones, so then each account
     * of this server missing from the page is read on its own.
     *
     * @return list<array<string,mixed>>
     */
    private static function pending(UsageApi $api, int $serverId, float $deadline): array
    {
        $page = $api->pendingSettlements(self::$pageSize);
        if (count($page) < self::$pageSize) {
            return $page;
        }
        $seen = [];
        foreach ($page as $row) {
            $seen[strtolower((string) ($row['usageAccountUuid'] ?? ''))] = true;
        }
        $read = 0;
        foreach (UsageStore::accountUuids($serverId) as $uuid) {
            if (isset($seen[$uuid]) || microtime(true) >= $deadline) {
                continue;
            }
            try {
                $rows = $api->pendingSettlements(UsageApi::BATCH, $uuid);
            } catch (\Throwable) {
                continue;
            }
            $read++;
            foreach ($rows as $row) {
                $page[] = $row;
            }
        }
        Logger::logCall('UsageSettlements', ['serverId' => $serverId], ['fullPage' => self::$pageSize, 'accountsReadAlone' => $read]);
        return $page;
    }

    /**
     * @param array<string,array{settlementUuid:string,appliedCents:int,creditAfterCents:int,readAt:string}> $confirmations
     * @param array<string,int> $counts
     */
    private static function send(UsageApi $api, int $serverId, array $confirmations, array &$counts): void
    {
        foreach (array_chunk($confirmations, UsageApi::BATCH, true) as $chunk) {
            try {
                $results = $api->confirmSettlements(array_values($chunk));
            } catch (\Throwable $error) {
                // Stays `debited`: the next run confirms without removing again.
                $counts['failed'] += count($chunk);
                Logger::logCall('UsageSettlementConfirm', ['serverId' => $serverId, 'count' => count($chunk)], [
                    'error' => UsageApi::errorCode($error) ?: 'request_failed',
                ]);
                continue;
            }
            foreach ($results as $result) {
                $uuid = (string) ($result['settlementUuid'] ?? '');
                if (!isset($chunk[$uuid])) {
                    continue;
                }
                $outcome = (string) ($result['result'] ?? '');
                if (in_array($outcome, ['applied', 'partial', 'already_confirmed'], true)) {
                    UsageStore::saveDebit($uuid, ['state' => UsageStore::CONFIRMED, 'confirm_result' => $outcome, 'last_error' => null]);
                    $counts['confirmed']++;
                    $counts['partial'] += $outcome === 'partial' ? 1 : 0;
                    $local = UsageStore::debit($uuid);
                    if ($local !== null) {
                        // The credit after the debit was the ceiling report.
                        $state = is_array($result['ceiling'] ?? null) ? (string) ($result['ceiling']['state'] ?? '') : '';
                        UsageStore::markReported((string) $local['usage_account_uuid'], (int) $local['credit_after_cents'], (string) $local['read_at'], 'after_debit', $state !== '' ? $state : null);
                    }
                } else {
                    // conflict, not_found, invalid_amount: a person decides.
                    UsageStore::saveDebit($uuid, ['state' => UsageStore::REVIEW, 'confirm_result' => substr($outcome === '' ? 'unknown' : $outcome, 0, 32)]);
                    $counts['failed']++;
                }
            }
        }
    }

    /**
     * Steps 2.2 to 2.5 for one settlement, under its client lock.
     *
     * @param array{uuid:string,reference:string,usageAccountUuid:string,currency:string,amountCents:int,hourStart:string,hourEnd:string} $item
     * @param array<string,mixed>|null $local
     * @return array{applied:int,creditAfter:int,readAt:string}|null
     */
    private static function debit(array $item, int $clientId, int $serverId, ?array $local): ?array
    {
        $credit = ClientCredit::read($clientId);
        if ($credit === null) {
            UsageStore::saveDebit($item['uuid'], self::base($item, $clientId, $serverId) + ['state' => UsageStore::DEBITING, 'last_error' => 'credit_unavailable']);
            return null;
        }
        if ($credit['currency'] !== $item['currency']) {
            self::review($item, $clientId, $serverId, 'currency_mismatch');
            return null;
        }
        $readAt = CeilingReporter::now();
        // The credit log is searched only to recover a run that stopped
        // between AddCredit and the local record, never for a new settlement.
        $already = null;
        if ($local !== null && $local['state'] === UsageStore::DEBITING) {
            $created = strtotime((string) ($local['created_at'] ?? '')) ?: time();
            // WHMCS dates the credit line in its own timezone: one day earlier.
            $already = ClientCredit::removedFor($clientId, $item['reference'], $item['uuid'], gmdate('Y-m-d', $created - 86400));
        }
        if ($already !== null) {
            // A previous run removed it and stopped before recording: never
            // remove twice, confirm what the credit log shows.
            $applied = min($already, $item['amountCents']);
            $creditAfter = max(0, $credit['creditCents']);
        } else {
            $applied = max(0, min($credit['creditCents'], $item['amountCents']));
            UsageStore::saveDebit($item['uuid'], self::base($item, $clientId, $serverId) + [
                'state' => UsageStore::DEBITING, 'applied_cents' => $applied, 'last_error' => null,
            ]);
            $creditAfter = max(0, $credit['creditCents']);
            if ($applied > 0) {
                $balance = ClientCredit::remove($clientId, $applied, UsageText::debitDescription(
                    UsageText::clientLocale($clientId),
                    $item['hourStart'],
                    $item['hourEnd'],
                    $item['reference'],
                    $item['uuid']
                ));
                if ($balance === null) {
                    UsageStore::saveDebit($item['uuid'], ['last_error' => 'add_credit_failed']);
                    return null;
                }
                $creditAfter = max(0, $balance);
            }
        }
        UsageStore::saveDebit($item['uuid'], self::base($item, $clientId, $serverId) + [
            'state' => UsageStore::DEBITED,
            'applied_cents' => $applied,
            'credit_after_cents' => $creditAfter,
            'read_at' => $readAt,
            'last_error' => null,
        ]);
        return ['applied' => $applied, 'creditAfter' => $creditAfter, 'readAt' => $readAt];
    }

    /** @return array{settlementUuid:string,appliedCents:int,creditAfterCents:int,readAt:string} */
    private static function confirmation(string $uuid, int $applied, int $creditAfter, string $readAt): array
    {
        return ['settlementUuid' => $uuid, 'appliedCents' => $applied, 'creditAfterCents' => $creditAfter, 'readAt' => $readAt];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{uuid:string,reference:string,usageAccountUuid:string,currency:string,amountCents:int,hourStart:string,hourEnd:string,externalServiceIds:array<string,string>}|null
     */
    public static function normalize(array $raw): ?array
    {
        $uuid = strtolower(trim((string) ($raw['uuid'] ?? '')));
        $account = strtolower(trim((string) ($raw['usageAccountUuid'] ?? '')));
        $reference = trim((string) ($raw['reference'] ?? ''));
        $currency = strtoupper(trim((string) ($raw['currency'] ?? '')));
        $amount = $raw['amountCents'] ?? null;
        $pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
        if (preg_match($pattern, $uuid) !== 1 || preg_match($pattern, $account) !== 1
            || preg_match('/^[A-Za-z0-9]{6,16}$/', $reference) !== 1
            || !in_array($currency, UsageApi::CURRENCIES, true)
            || !is_int($amount) || $amount < 1
            || ($raw['status'] ?? 'pending') !== 'pending') {
            return null;
        }
        $services = [];
        foreach (['gpu', 'ai'] as $capability) {
            $value = is_array($raw['externalServiceIds'] ?? null) ? ($raw['externalServiceIds'][$capability] ?? null) : null;
            if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
                $services[$capability] = $value;
            }
        }
        return [
            'uuid' => $uuid,
            'reference' => $reference,
            'usageAccountUuid' => $account,
            'currency' => $currency,
            'amountCents' => $amount,
            'hourStart' => (string) ($raw['hourStart'] ?? ''),
            'hourEnd' => (string) ($raw['hourEnd'] ?? ''),
            'externalServiceIds' => $services,
        ];
    }

    /** @param array<string,mixed> $item */
    private static function clientFor(array $item, int $serverId): int
    {
        $account = UsageStore::account((string) $item['usageAccountUuid']);
        if ($account !== null && (int) $account['server_id'] === $serverId) {
            return (int) $account['client_id'];
        }
        // The account answer may have been lost: the service ids still
        // name the WHMCS client, on this server only.
        foreach ($item['externalServiceIds'] as $serviceId) {
            try {
                $row = Capsule::table('tblhosting')->where('id', (int) $serviceId)->where('server', $serverId)->first(['userid']);
            } catch (\Throwable) {
                $row = null;
            }
            if ($row !== null && (int) ($row->userid ?? 0) > 0) {
                return (int) $row->userid;
            }
        }
        return 0;
    }

    /** @param array<string,mixed> $item @return array<string,mixed> */
    private static function base(array $item, int $clientId, int $serverId): array
    {
        return [
            'usage_account_uuid' => (string) $item['usageAccountUuid'],
            'client_id' => $clientId,
            'server_id' => $serverId,
            'reference' => (string) $item['reference'],
            'currency' => (string) $item['currency'],
            'amount_cents' => (int) $item['amountCents'],
        ];
    }

    /** @param array<string,mixed> $item */
    private static function review(array $item, int $clientId, int $serverId, string $reason): void
    {
        $local = UsageStore::debit((string) $item['uuid']);
        if ($local !== null && in_array($local['state'], [UsageStore::DEBITED, UsageStore::CONFIRMED], true)) {
            return;
        }
        UsageStore::saveDebit((string) $item['uuid'], self::base($item, $clientId, $serverId) + ['state' => UsageStore::REVIEW, 'last_error' => $reason]);
    }
}
