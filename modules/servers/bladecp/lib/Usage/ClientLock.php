<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Usage;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The single lock of a WHMCS client for its usage credit.
 *
 * The debit of a settlement and the ceiling report of the same client pass
 * through it: between removing the credit and confirming the settlement, no
 * report of that client leaves, so BladeCP never counts the same amount
 * twice. MySQL named locks cross PHP processes (cron, webhook, client area);
 * SQLite and local runs use a file lock with the same semantics.
 *
 * Re-entrant inside one process: a nested acquire for a client already held
 * returns a release that does nothing.
 */
final class ClientLock
{
    /** @var array<int,int> */
    private static array $held = [];

    /** @return (\Closure():void)|null `null` when another process holds the client */
    public static function acquire(int $clientId, int $waitSeconds = 0): ?\Closure
    {
        if ($clientId <= 0) {
            return null;
        }
        if (isset(self::$held[$clientId])) {
            self::$held[$clientId]++;
            return static function () use ($clientId): void {
                if (isset(self::$held[$clientId]) && self::$held[$clientId] > 1) {
                    self::$held[$clientId]--;
                }
            };
        }
        $database = self::database($clientId, $waitSeconds);
        if ($database === false) {
            return null;
        }
        $release = $database ?? self::file($clientId, $waitSeconds);
        if ($release === null) {
            return null;
        }
        self::$held[$clientId] = 1;
        return static function () use ($clientId, $release): void {
            unset(self::$held[$clientId]);
            $release();
        };
    }

    public static function heldHere(int $clientId): bool
    {
        return isset(self::$held[$clientId]);
    }

    /** @return \Closure|false|null release, `false` when busy, `null` when MySQL is not in use */
    private static function database(int $clientId, int $waitSeconds): \Closure|false|null
    {
        try {
            if (!class_exists(Capsule::class)) {
                return null;
            }
            $connection = Capsule::connection();
            if (strtolower((string) $connection->getDriverName()) !== 'mysql') {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        try {
            // Named locks are server-wide in MySQL: scope them to this database.
            $name = 'bladecp_uc_' . substr(hash('sha256', (string) $connection->getDatabaseName() . ':' . $clientId), 0, 48);
            $rows = $connection->select('SELECT GET_LOCK(?, ?) AS acquired', [$name, max(0, min(10, $waitSeconds))]);
            $row = $rows[0] ?? null;
            if ((int) (is_object($row) ? ($row->acquired ?? 0) : ($row['acquired'] ?? 0)) !== 1) {
                // Held elsewhere: busy, never fall back to a file lock.
                return false;
            }
        } catch (\Throwable) {
            // On MySQL a file lock does not exclude whoever holds GET_LOCK in
            // another process: a failed GET_LOCK is busy, not "no MySQL".
            return false;
        }
        return static function () use ($connection, $name): void {
            try {
                $connection->select('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (\Throwable) {
            }
        };
    }

    private static function file(int $clientId, int $waitSeconds): ?\Closure
    {
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'bladecp-usage-client-' . hash('sha256', self::scope() . ':' . $clientId) . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return null;
        }
        $deadline = microtime(true) + max(0, $waitSeconds);
        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                return static function () use ($handle): void {
                    @flock($handle, LOCK_UN);
                    @fclose($handle);
                };
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        @fclose($handle);
        return null;
    }

    /** Separates installations sharing a temporary directory. */
    private static function scope(): string
    {
        return defined('ROOTDIR') ? (string) constant('ROOTDIR') : __DIR__;
    }
}
