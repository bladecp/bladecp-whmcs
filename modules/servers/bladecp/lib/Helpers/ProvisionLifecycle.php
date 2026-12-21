<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Helpers;

use WHMCS\Module\Server\Bladecp\Api\Client;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Reads the current state of an infrastructure service before a lifecycle
 * change and derives the Idempotency-Key from that state.
 *
 * The API replays a completed Idempotency-Key for 24 hours. A key that only
 * names the operation ("suspend") would turn suspend, reactivate and suspend
 * again on the same day into a silent replay of the first answer. The key
 * therefore carries a token of the state the operation starts from: a retry
 * of the same attempt reuses it, a later attempt from a new state does not.
 */
final class ProvisionLifecycle
{
    public const ACTIVE = ['active', 'running', 'provisioned'];
    public const SUSPENDED = ['suspended'];
    /** States in which the service is already gone or on its way out. */
    public const ENDED = ['terminating', 'deleting', 'deleted', 'terminated', 'cancelled', 'canceled'];

    /**
     * @return array{status:string,token:string,data:array<string,mixed>}|null
     *         `null` when the current state cannot be confirmed.
     */
    public static function snapshot(Client $client, string $uuid): ?array
    {
        try {
            $data = $client->get('/provisions/' . rawurlencode($uuid));
        } catch (\Throwable) {
            return null;
        }
        $returned = trim((string) ($data['uuid'] ?? ''));
        $status = strtolower(trim((string) ($data['status'] ?? '')));
        if ($status === '' || ($returned !== '' && !hash_equals($uuid, $returned))) {
            return null;
        }
        $updatedAt = trim((string) ($data['updatedAt'] ?? $data['updated_at'] ?? ''));
        if ($updatedAt === '') {
            // Without a change marker the state alone cannot tell two
            // attempts apart. The lifecycle routes are idempotent by state on
            // the API, so a fresh nonce is the safe choice.
            $token = bin2hex(random_bytes(8));
        } else {
            $token = substr(hash('sha256', implode('|', [
                $status,
                $updatedAt,
                (string) ($data['partnerPlanId'] ?? $data['partner_plan_id'] ?? ''),
            ])), 0, 16);
        }
        return ['status' => $status, 'token' => $token, 'data' => $data];
    }

    /** @param array{token:string} $snapshot */
    public static function key(mixed $serviceId, string $operation, array $snapshot): string
    {
        $serviceId = trim((string) $serviceId);
        return 'whmcs-' . ($serviceId === '' ? '0' : $serviceId)
            . '-' . $operation . '-s' . $snapshot['token'];
    }

    /** @param array<string,mixed> $response @param list<string> $expected */
    public static function confirms(array $response, string $uuid, array $expected): bool
    {
        $returned = trim((string) ($response['uuid'] ?? ''));
        if ($returned !== '' && !hash_equals($uuid, $returned)) {
            return false;
        }
        $status = strtolower(trim((string) ($response['status'] ?? '')));
        $target = strtolower(trim((string) ($response['targetStatus'] ?? '')));
        return in_array($status, $expected, true) || in_array($target, $expected, true);
    }
}
