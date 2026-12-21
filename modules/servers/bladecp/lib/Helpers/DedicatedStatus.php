<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Helpers;

use WHMCS\Module\Server\Bladecp\Api\Client;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Keeps the manual delivery state of a Dedicated service current.
 *
 * The state saved at creation ("pending_manual") used to be the only one the
 * module ever knew, so a delivered server stayed blocked for suspension and
 * termination. Lifecycle actions and the client area read the live state and
 * save it when it changed; BladeCP notices update it as well.
 */
final class DedicatedStatus
{
    public const FIELD = 'BladeCP Provision Status';
    public const PENDING_MANUAL = 'pending_manual';

    public static function stored(array $params): string
    {
        return strtolower(trim((string) ServiceProperties::get($params, self::FIELD, '')));
    }

    /**
     * Live state when BladeCP answers, saved when it differs from the stored
     * one; otherwise the stored state, so an unreachable API never unblocks a
     * server that is still awaiting delivery.
     */
    public static function refresh(array $params): string
    {
        $stored = self::stored($params);
        $uuid = ServiceProperties::provisionUuid($params);
        if ($uuid === null) {
            return $stored;
        }
        $snapshot = ProvisionLifecycle::snapshot(Client::fromParams($params), $uuid);
        if ($snapshot === null) {
            return $stored;
        }
        self::remember($params, $snapshot['status']);
        return $snapshot['status'];
    }

    /** Saves a live state read elsewhere (for example, by the client area). */
    public static function remember(array $params, string $live): void
    {
        $live = strtolower(trim($live));
        if ($live === '' || preg_match('/^[a-z_]{1,40}$/', $live) !== 1 || $live === self::stored($params)) {
            return;
        }
        try {
            ServiceProperties::save($params, [self::FIELD => $live]);
        } catch (\Throwable) {
            // The live state still decides this request.
        }
    }
}
