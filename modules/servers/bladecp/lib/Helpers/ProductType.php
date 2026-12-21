<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Helpers;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Discriminator: the `BladeCP Product Type` ConfigOption decides which
 * Product types are parsed here. Their configuration and operational
 * capabilities live in ProductCapability, the single source of truth.
 */
final class ProductType
{
    public const STACK_CONTAINER = 'stack-container';
    public const EDGE_CLOUD = 'edge-cloud';
    public const DEDICATED = 'dedicated';
    public const VIBE = 'vibe';
    /** On-demand GPU sold by the partner: opens or enables a usage account. */
    public const GPU = 'gpu';
    /** AI models sold by the partner: opens or enables a usage account. */
    public const AI = 'ai';
    /** Product types backed by a usage account instead of a provision. */
    public const USAGE_TYPES = [self::GPU, self::AI];

    public static function isUsage(string $type): bool
    {
        return in_array(strtolower(trim($type)), self::USAGE_TYPES, true);
    }

    /** Resolve the canonical Customer API product type from WHMCS params. */
    public static function getFromParams(array $params): string
    {
        $raw = $params['configoptions']['BladeCP Product Type']
            ?? $params['configoption1']
            ?? null;
        $value = is_string($raw) ? trim(strtolower($raw)) : '';

        if (!ProductCapability::recognizes($value)) {
            $shown = $value === '' ? 'ausente' : $value;
            throw new \RuntimeException(
                "BladeCP: tipo de produto não suportado ou ausente ('{$shown}')."
            );
        }

        return $value;
    }

    /** Return the handler namespace for an operational product type. */
    public static function namespaceFor(string $type): string
    {
        return ProductCapability::namespaceFor($type);
    }
}
