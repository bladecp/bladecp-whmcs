<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Api;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Partner usage-account routes of the Customer API (GPU and AI models sold
 * through WHMCS). Every shape follows the usage-account contract: money is
 * in micros, except the integer cents WHMCS acts on (`*Cents`).
 *
 * This class only talks to the API. It never logs a request or a response:
 * an SSO link is a one-time credential.
 */
final class UsageApi
{
    public const CAPABILITIES = ['gpu', 'ai'];
    public const CURRENCIES = ['BRL', 'USD', 'EUR'];
    /** Batch size accepted by the ceiling and settlement routes. */
    public const BATCH = 100;
    // The client adds /api/v1/customer: these are the /customer/usage routes.
    private const BASE = '/usage';

    public function __construct(private Client $client)
    {
    }

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * Opens the usage account or enables a capability on the live account of
     * the same WHMCS Client Account. Nothing is created besides the account.
     *
     * @param array{externalServiceId:string,capability:string,currency:string,externalUserSubject:string,externalClientAccountId:string,limits?:array<string,mixed>} $body
     * @return array<string,mixed>
     */
    public function createAccount(array $body, string $idempotencyKey): array
    {
        return $this->client->post(self::BASE . '/accounts', $body, ['Idempotency-Key' => $idempotencyKey]);
    }

    /** @return array<string,mixed> */
    public function account(string $uuid): array
    {
        return $this->client->get(self::BASE . '/accounts/' . rawurlencode($uuid));
    }

    /** The account of a WHMCS service, or `null` when none exists. */
    public function accountByExternalService(string $serviceId): ?array
    {
        $data = $this->client->get(self::BASE . '/accounts/by-external-service/' . rawurlencode($serviceId));
        if (($data['found'] ?? false) !== true || !is_array($data['account'] ?? null)) {
            return null;
        }
        return $data['account'];
    }

    /**
     * @param array<string,mixed> $limits absent fields do not change, null clears
     * @return array<string,mixed>
     */
    public function updateLimits(string $uuid, array $limits, ?int $expectedResourceVersion = null): array
    {
        $body = ['limits' => $limits];
        if ($expectedResourceVersion !== null) {
            $body['expectedResourceVersion'] = $expectedResourceVersion;
        }
        return $this->client->patch(self::BASE . '/accounts/' . rawurlencode($uuid), $body);
    }

    /** @return array<string,mixed> */
    public function suspend(string $uuid, string $capability, string $reason, string $idempotencyKey): array
    {
        return $this->client->post(
            self::BASE . '/accounts/' . rawurlencode($uuid) . '/suspend',
            ['capability' => $capability, 'reason' => $reason],
            ['Idempotency-Key' => $idempotencyKey]
        );
    }

    /** @return array<string,mixed> */
    public function reactivate(string $uuid, string $capability, string $idempotencyKey): array
    {
        return $this->client->post(
            self::BASE . '/accounts/' . rawurlencode($uuid) . '/reactivate',
            ['capability' => $capability],
            ['Idempotency-Key' => $idempotencyKey]
        );
    }

    /** @return array<string,mixed> */
    public function terminate(string $uuid, string $capability, string $idempotencyKey): array
    {
        return $this->client->delete(
            self::BASE . '/accounts/' . rawurlencode($uuid) . '?capability=' . rawurlencode($capability),
            [],
            ['Idempotency-Key' => $idempotencyKey]
        );
    }

    /** One-time Panel entry link; `null` when the answer is not a safe https URL. */
    public function ssoLink(string $uuid, string $destination, int $ttlSeconds = 300): ?string
    {
        $data = $this->client->post(
            self::BASE . '/accounts/' . rawurlencode($uuid) . '/sso-link',
            ['destination' => $destination, 'ttlSeconds' => max(60, min(900, $ttlSeconds))]
        );
        $url = is_string($data['url'] ?? null) ? trim($data['url']) : '';
        return self::httpsUrl($url) ? $url : null;
    }

    /** @return array<string,mixed> */
    public function hibernateAll(string $uuid, string $idempotencyKey): array
    {
        return $this->client->post(
            self::BASE . '/accounts/' . rawurlencode($uuid) . '/gpu/hibernate-all',
            [],
            ['Idempotency-Key' => $idempotencyKey]
        );
    }

    /** @return list<array<string,mixed>> */
    public function machines(string $uuid): array
    {
        return self::rows($this->client->get(self::BASE . '/accounts/' . rawurlencode($uuid) . '/gpu/instances'));
    }

    /** @return list<array<string,mixed>> */
    public function keys(string $uuid): array
    {
        return self::rows($this->client->get(self::BASE . '/accounts/' . rawurlencode($uuid) . '/ai/keys'));
    }

    /** @return array<string,mixed> */
    public function usage(string $uuid, string $from, string $to, string $group = 'day'): array
    {
        return $this->client->get(self::BASE . '/accounts/' . rawurlencode($uuid) . '/usage?'
            . http_build_query(['from' => $from, 'to' => $to, 'group' => $group], '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Ceiling reports, at most one batch.
     *
     * @param list<array{usageAccountUuid:string,creditCents:int,currency:string,readAt:string,source:string,addFundsUrl?:string}> $reports
     * @return list<array<string,mixed>> one result per item
     */
    public function reportCeilings(array $reports): array
    {
        $data = $this->client->post(self::BASE . '/ceilings', ['reports' => array_values($reports)]);
        return self::results($data);
    }

    /** @return list<array<string,mixed>> pending settlements, oldest first */
    public function pendingSettlements(int $limit = self::BATCH, ?string $usageAccountUuid = null): array
    {
        $query = ['status' => 'pending', 'limit' => max(1, min(500, $limit))];
        if ($usageAccountUuid !== null) {
            $query['usageAccountUuid'] = $usageAccountUuid;
        }
        return self::rows($this->client->getEnvelope(self::BASE . '/settlements?'
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986))['data'] ?? []);
    }

    /**
     * @param list<array{settlementUuid:string,appliedCents:int,creditAfterCents:int,readAt:string,whmcsCreditRef?:string}> $confirmations
     * @return list<array<string,mixed>>
     */
    public function confirmSettlements(array $confirmations): array
    {
        $data = $this->client->post(self::BASE . '/settlements/confirm', ['confirmations' => array_values($confirmations)]);
        return self::results($data);
    }

    /** @return array<string,mixed> */
    public function catalog(string $currency): array
    {
        return $this->client->get(self::BASE . '/catalog?currency=' . rawurlencode($currency));
    }

    /** @return array<string,mixed> */
    public function wallet(): array
    {
        return $this->client->get(self::BASE . '/wallet');
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function issueIdentityLinkIntent(array $payload, string $idempotencyKey): array
    {
        return $this->client->post(self::BASE . '/identity-link-intents', $payload, ['Idempotency-Key' => $idempotencyKey]);
    }

    /** @return array<string,mixed> */
    public function exchangeIdentityLinkIntent(string $intentId, string $code, string $verifier, string $idempotencyKey): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,256}$/', $intentId) !== 1) {
            throw new \InvalidArgumentException('Invalid identity link intent.');
        }
        return $this->client->post(
            self::BASE . '/identity-link-intents/' . rawurlencode($intentId) . '/exchange',
            ['authorizationCode' => $code, 'codeVerifier' => $verifier],
            ['Idempotency-Key' => $idempotencyKey]
        );
    }

    /** Stable error code of a failed call (`identity_link_required`, ...), or ''. */
    public static function errorCode(\Throwable $error): string
    {
        if (!property_exists($error, 'body') || !is_array($error->body)) {
            return '';
        }
        $body = $error->body;
        $code = $body['code'] ?? (is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null);
        return is_string($code) && preg_match('/^[a-z0-9_]{2,64}$/', $code) === 1 ? $code : '';
    }

    public static function httpStatus(\Throwable $error): int
    {
        return property_exists($error, 'httpStatus') && is_int($error->httpStatus) ? $error->httpStatus : 0;
    }

    /**
     * Minimal validated view of a usage account: enough to drive the WHMCS
     * lifecycle. `null` when the answer does not describe an account.
     *
     * @param array<string,mixed> $raw
     * @return array{uuid:string,status:string,currency:string,resourceVersion:int,capabilities:array<string,?array{status:string,externalServiceId:string,resourceVersion:int}>,raw:array<string,mixed>}|null
     */
    public static function view(array $raw): ?array
    {
        $uuid = is_string($raw['uuid'] ?? null) ? trim($raw['uuid']) : '';
        $status = is_string($raw['status'] ?? null) ? strtolower(trim($raw['status'])) : '';
        $version = filter_var($raw['resourceVersion'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid) !== 1
            || !in_array($status, ['active', 'suspended', 'terminating', 'terminated'], true)
            || $version === false) {
            return null;
        }
        $capabilities = [];
        foreach (self::CAPABILITIES as $capability) {
            $entry = is_array($raw['capabilities'] ?? null) ? ($raw['capabilities'][$capability] ?? null) : null;
            $capabilities[$capability] = is_array($entry) && is_string($entry['status'] ?? null)
                ? [
                    'status' => strtolower(trim($entry['status'])),
                    'externalServiceId' => trim((string) ($entry['externalServiceId'] ?? '')),
                    'resourceVersion' => (int) ($entry['resourceVersion'] ?? 0),
                ]
                : null;
        }
        return [
            'uuid' => strtolower($uuid),
            'status' => $status,
            'currency' => strtoupper(trim((string) ($raw['currency'] ?? ''))),
            'resourceVersion' => (int) $version,
            'capabilities' => $capabilities,
            'raw' => $raw,
        ];
    }

    public static function httpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && trim((string) ($parts['host'] ?? '')) !== ''
            && !isset($parts['user'], $parts['pass']);
    }

    /** @return list<array<string,mixed>> */
    private static function rows(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }
        return array_values(array_filter($data, 'is_array'));
    }

    /** @param array<string,mixed> $data @return list<array<string,mixed>> */
    private static function results(array $data): array
    {
        return is_array($data['results'] ?? null) ? array_values(array_filter($data['results'], 'is_array')) : [];
    }
}
