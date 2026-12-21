<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Bladecp\Api\UsageApi;
use WHMCS\Module\Server\Bladecp\Helpers\Logger;
use WHMCS\Module\Server\Bladecp\Helpers\ServerConfig;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Reports each customer's WHMCS credit to BladeCP as the ceiling of the
 * usage account. BladeCP never turns this credit into a balance; it only
 * stops new consumption beyond it.
 *
 * When: every heartbeat (5 minutes) even without change; at once when the
 * credit changed (InvoicePaid, AddTransaction, client area, the module cron
 * every minute); after each debit the credit goes in the confirmation.
 *
 * Order rule: a report runs under the client lock and never for a client
 * with a debit removed from the credit and not yet confirmed.
 */
final class CeilingReporter
{
    public const HEARTBEAT_SECONDS = 300;
    public const SOURCES = ['cron', 'invoice_paid', 'add_transaction', 'client_area', 'admin'];

    /** @var (callable(int):?UsageApi)|null tests replace the API per server */
    public static $apiFactory = null;

    /**
     * Cron task: reports the accounts whose credit changed or whose last
     * report is older than the heartbeat.
     *
     * @return array<string,int>
     */
    public static function run(float $deadline, ?int $now = null): array
    {
        $now ??= time();
        $totals = ['servers' => 0, 'sent' => 0, 'accepted' => 0, 'skipped' => 0, 'failed' => 0];
        foreach (UsageStore::serverIds() as $serverId) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $totals['servers']++;
            $due = [];
            $credits = self::storedCredits(UsageStore::clientIds($serverId));
            foreach (UsageStore::liveAccounts($serverId) as $account) {
                $clientId = (int) $account['client_id'];
                $changed = !array_key_exists($clientId, $credits)
                    || $credits[$clientId] !== ($account['reported_credit_cents'] === null ? null : (int) $account['reported_credit_cents']);
                $stale = $now - (int) ($account['reported_at'] ?? 0) >= self::HEARTBEAT_SECONDS;
                if ($changed || $stale || (int) ($account['dirty'] ?? 0) === 1) {
                    $due[] = $account;
                }
            }
            $result = self::send($serverId, $due, 'cron', $deadline);
            foreach ($result as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }
        }
        return $totals;
    }

    /**
     * Reports the live accounts of one client now (hooks and client area).
     * A busy client lock means a debit is running: the confirmation carries
     * the credit, and the account stays marked for the next cron run.
     *
     * @return array<string,int>
     */
    public static function reportClient(int $clientId, string $source): array
    {
        if ($clientId <= 0) {
            return ['sent' => 0];
        }
        UsageStore::markClientDirty($clientId);
        $totals = ['sent' => 0, 'accepted' => 0, 'skipped' => 0, 'failed' => 0];
        foreach (UsageStore::serverIds() as $serverId) {
            $accounts = UsageStore::liveAccounts($serverId, $clientId);
            if ($accounts === []) {
                continue;
            }
            foreach (self::send($serverId, $accounts, $source, microtime(true) + 10) as $key => $value) {
                $totals[$key] = ($totals[$key] ?? 0) + $value;
            }
        }
        return $totals;
    }

    /**
     * @param list<array<string,mixed>> $accounts
     * @return array{sent:int,accepted:int,skipped:int,failed:int}
     */
    public static function send(int $serverId, array $accounts, string $source, float $deadline): array
    {
        $counts = ['sent' => 0, 'accepted' => 0, 'skipped' => 0, 'failed' => 0];
        if ($accounts === []) {
            return $counts;
        }
        $api = self::api($serverId);
        if ($api === null) {
            $counts['failed'] += count($accounts);
            return $counts;
        }
        $source = in_array($source, self::SOURCES, true) ? $source : 'cron';
        $addFundsUrl = ClientCredit::addFundsUrl();
        foreach (array_chunk($accounts, UsageApi::BATCH) as $chunk) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $locks = [];
            $reports = [];
            try {
                foreach ($chunk as $account) {
                    $clientId = (int) $account['client_id'];
                    $uuid = (string) $account['usage_account_uuid'];
                    if (!isset($locks[$clientId])) {
                        $release = ClientLock::acquire($clientId, 0);
                        if ($release === null) {
                            $counts['skipped']++;
                            continue;
                        }
                        $locks[$clientId] = $release;
                    }
                    // A removed and unconfirmed debit is reported by its
                    // confirmation: confirm what is waiting (an answer may
                    // have been lost) before giving up on the report.
                    if (UsageStore::unconfirmedDebits($clientId) > 0
                        && SettlementRunner::confirmDebited($api, $serverId, $clientId) > 0) {
                        $counts['skipped']++;
                        continue;
                    }
                    $credit = ClientCredit::read($clientId);
                    if ($credit === null) {
                        $counts['failed']++;
                        continue;
                    }
                    $report = [
                        'usageAccountUuid' => $uuid,
                        'creditCents' => max(0, $credit['creditCents']),
                        'currency' => $credit['currency'],
                        'readAt' => self::now(),
                        'source' => $source,
                    ];
                    if ($addFundsUrl !== null) {
                        $report['addFundsUrl'] = $addFundsUrl;
                    }
                    $reports[$uuid] = $report;
                }
                if ($reports === []) {
                    continue;
                }
                $counts['sent'] += count($reports);
                try {
                    $results = $api->reportCeilings(array_values($reports));
                } catch (\Throwable $error) {
                    $counts['failed'] += count($reports);
                    Logger::logCall('UsageCeilingReport', ['serverId' => $serverId, 'count' => count($reports)], [
                        'error' => UsageApi::errorCode($error) ?: 'request_failed',
                    ]);
                    continue;
                }
                foreach ($results as $result) {
                    $uuid = (string) ($result['usageAccountUuid'] ?? '');
                    if (!isset($reports[$uuid])) {
                        continue;
                    }
                    $outcome = (string) ($result['result'] ?? '');
                    $state = is_array($result['ceiling'] ?? null) ? (string) ($result['ceiling']['state'] ?? '') : '';
                    if ($outcome === 'accepted') {
                        $counts['accepted']++;
                    }
                    UsageStore::markReported(
                        $uuid,
                        in_array($outcome, ['accepted', 'ignored_older'], true) ? (int) $reports[$uuid]['creditCents'] : null,
                        (string) $reports[$uuid]['readAt'],
                        $outcome === '' ? 'unknown' : substr($outcome, 0, 32),
                        $state !== '' ? substr($state, 0, 16) : null
                    );
                }
            } finally {
                foreach ($locks as $release) {
                    $release();
                }
            }
        }
        return $counts;
    }

    public static function api(int $serverId): ?UsageApi
    {
        if (is_callable(self::$apiFactory)) {
            return (self::$apiFactory)($serverId);
        }
        $client = ServerConfig::clientForServerId($serverId);
        return $client === null ? null : new UsageApi($client);
    }

    /** ISO UTC with milliseconds, as the contract dates. */
    public static function now(): string
    {
        $micro = microtime(true);
        return gmdate('Y-m-d\TH:i:s', (int) $micro) . '.' . str_pad((string) (int) (($micro - floor($micro)) * 1000), 3, '0', STR_PAD_LEFT) . 'Z';
    }

    /**
     * Credit stored for each client, in one read: only to decide who is due.
     * The value reported is always read again under the client lock.
     *
     * @param list<int> $clientIds
     * @return array<int,int>
     */
    private static function storedCredits(array $clientIds): array
    {
        if ($clientIds === [] || !class_exists(Capsule::class)) {
            return [];
        }
        $credits = [];
        try {
            foreach (array_chunk($clientIds, 500) as $chunk) {
                foreach (Capsule::table('tblclients')->whereIn('id', $chunk)->get(['id', 'credit']) as $row) {
                    $cents = ClientCredit::toCents((string) ($row->credit ?? ''));
                    if ($cents !== null) {
                        $credits[(int) $row->id] = max(0, $cents);
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }
        return $credits;
    }
}
