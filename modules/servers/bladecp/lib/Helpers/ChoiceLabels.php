<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Helpers;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Names of the order form choices the module creates, in every language.
 *
 * Two choices are not components: the combo that lets the customer pick the
 * components one by one and the first entry of each component dropdown,
 * which leaves the category out. Their identities are COMBO_CUSTOM and
 * COMPONENT_NONE; WHMCS stores them under the name of its default language
 * (localName), so the order form, the invoice and the order email read in
 * that language, and the other languages get WHMCS dynamic translations, as
 * the default combo of the catalog does.
 *
 * Every place that reads a choice goes through canonical(): any of these
 * names, or one from an earlier release ("— Nenhum —", "— não incluir —"),
 * maps back to the identity, so a service ordered under another name, or a
 * value WHMCS hands over translated, resolves the same way.
 */
final class ChoiceLabels
{
    /** The combo that leaves the components to the customer. */
    public const COMBO_CUSTOM = 'Custom';
    /** First entry of a component dropdown: the category stays out. */
    public const COMPONENT_NONE = "Don't include";

    /** Names used by earlier releases, renamed in place by the options sync. */
    public const LEGACY = [
        '— Nenhum —' => self::COMBO_CUSTOM,
        '— não incluir —' => self::COMPONENT_NONE,
    ];

    /**
     * The name of each choice per WHMCS language. A language left out uses
     * the English one. The catalog's default combo keeps its catalog name
     * and is translated for English and Spanish.
     */
    public const NAMES = [
        self::COMBO_CUSTOM => [
            'english' => 'Custom',
            'portuguese-br' => 'Personalizado',
            'portuguese-pt' => 'Personalizado',
            'spanish' => 'Personalizado',
        ],
        self::COMPONENT_NONE => [
            'english' => "Don't include",
            'portuguese-br' => 'Não incluir',
            'portuguese-pt' => 'Não incluir',
            'spanish' => 'No incluir',
        ],
        'Padrão' => [
            'english' => 'Standard',
            'spanish' => 'Estándar',
        ],
    ];

    private static ?string $defaultLanguage = null;

    /** The identity of a choice, from any of its names, current or earlier. */
    public static function canonical(string $label): string
    {
        $label = trim($label);
        if (isset(self::LEGACY[$label])) {
            return self::LEGACY[$label];
        }
        if (isset(self::NAMES[$label])) {
            return $label;
        }
        foreach (self::NAMES as $identity => $names) {
            if (in_array($label, $names, true)) {
                return $identity;
            }
        }
        return $label;
    }

    public static function isComboCustom(string $label): bool
    {
        return self::canonical($label) === self::COMBO_CUSTOM;
    }

    public static function isComponentNone(string $label): bool
    {
        return self::canonical($label) === self::COMPONENT_NONE;
    }

    /** True for an empty value and for the two choices that select nothing. */
    public static function isUnselected(string $label): bool
    {
        $label = trim($label);
        return $label === '' || $label === '0'
            || self::isComboCustom($label) || self::isComponentNone($label);
    }

    /**
     * The name of a choice in a WHMCS language. A language not listed gets
     * the English name of the two choices, and a catalog combo keeps its
     * catalog name.
     */
    public static function nameIn(string $identity, string $language): string
    {
        $names = self::NAMES[$identity] ?? [];
        $listed = $names[strtolower(trim($language))] ?? null;
        if ($listed !== null) {
            return $listed;
        }
        return in_array($identity, [self::COMBO_CUSTOM, self::COMPONENT_NONE], true)
            ? ($names['english'] ?? $identity)
            : $identity;
    }

    /**
     * Every name a choice may be stored under, mapped to its name in a
     * language, for the names that read differently there.
     *
     * @return array<string,string> stored name => name in the language
     */
    public static function displayMap(string $language): array
    {
        $map = [];
        foreach (self::NAMES as $identity => $names) {
            $shown = self::nameIn($identity, $language);
            $stored = array_merge([$identity], array_values($names), array_keys(self::LEGACY, $identity, true));
            foreach (array_unique($stored) as $name) {
                if ($name !== $shown) {
                    $map[$name] = $shown;
                }
            }
        }
        return $map;
    }

    /** The name WHMCS stores for a choice: the one of its default language. */
    public static function localName(string $identity): string
    {
        return self::nameIn($identity, self::defaultLanguage());
    }

    /**
     * Translations to store for a stored name: every language whose name
     * differs from it (the catalog's default combo keeps its catalog name in
     * any default language). Empty for a name ChoiceLabels does not know.
     *
     * @return array<string,string> language => name
     */
    public static function translationsFor(string $storedName): array
    {
        $identity = self::canonical($storedName);
        if (!isset(self::NAMES[$identity])) {
            return [];
        }
        $out = [];
        foreach (self::NAMES[$identity] as $language => $name) {
            if ($name !== $storedName) {
                $out[$language] = $name;
            }
        }
        return $out;
    }

    /** WHMCS default language (General Settings), English when unknown. */
    public static function defaultLanguage(): string
    {
        if (self::$defaultLanguage !== null) {
            return self::$defaultLanguage;
        }
        $language = 'english';
        try {
            if (class_exists(\WHMCS\Database\Capsule::class)) {
                $value = \WHMCS\Database\Capsule::table('tblconfiguration')
                    ->where('setting', 'Language')
                    ->value('value');
                if (is_string($value) && trim($value) !== '') {
                    $language = strtolower(trim($value));
                }
            }
        } catch (\Throwable) {
            // Fail-soft: the English names.
        }
        return self::$defaultLanguage = $language;
    }

    /** Tests: forget the cached default language. */
    public static function resetDefaultLanguage(?string $language = null): void
    {
        self::$defaultLanguage = $language;
    }
}
