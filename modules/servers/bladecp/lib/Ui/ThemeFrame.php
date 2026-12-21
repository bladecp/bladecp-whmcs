<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Ui;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Whether the active client area theme frames the GPU and AI module output
 * itself. A theme opts in with one property in its theme.yaml:
 *
 *     properties:
 *       bladecpUsageEmbedded: true
 *
 * Every other theme keeps the module's own card.
 */
final class ThemeFrame
{
    /** Tests only: forces the answer. */
    public static ?bool $override = null;

    public static function embedded(): bool
    {
        if (self::$override !== null) {
            return self::$override;
        }
        $file = self::themeFile();
        if ($file === null) {
            return false;
        }
        $yaml = @file_get_contents($file, false, null, 0, 65536);
        return is_string($yaml) && self::declares($yaml);
    }

    public static function declares(string $yaml): bool
    {
        return preg_match('/^[ \t]+bladecpUsageEmbedded:[ \t]*["\']?(true|yes|on|1)["\']?[ \t]*(#.*)?$/mi', $yaml) === 1;
    }

    private static function themeFile(): ?string
    {
        if (!defined('ROOTDIR')) {
            return null;
        }
        foreach (self::candidates() as $name) {
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) !== 1) {
                continue;
            }
            $file = rtrim((string) ROOTDIR, '/') . '/templates/' . $name . '/theme.yaml';
            if (is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    /** @return list<string> the theme picked in this session, then the system theme. */
    private static function candidates(): array
    {
        $names = [];
        if (is_array($_SESSION ?? null) && is_string($_SESSION['Template'] ?? null)) {
            $names[] = trim($_SESSION['Template']);
        }
        try {
            if (class_exists(\WHMCS\Config\Setting::class)) {
                $names[] = trim((string) \WHMCS\Config\Setting::getValue('Template'));
            }
        } catch (\Throwable) {
        }
        $names[] = trim((string) ($GLOBALS['CONFIG']['Template'] ?? ''));
        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }
}
