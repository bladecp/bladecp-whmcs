<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\Bladecp\Ui;

use WHMCS\Module\Server\Bladecp\Helpers\ChoiceLabels;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Shows the BladeCP choices in the customer's language on the cart pages.
 *
 * WHMCS keeps dynamic translations for option values, but the order form
 * prints the stored name, so the configure page, the cart and the order
 * summary would show the name of the default language ("Personalizado") to
 * a customer reading English. The cart page variables get the names of the
 * page language (ClientAreaPageCart), only for the options of the BladeCP
 * group, and the order summary, which WHMCS redraws by AJAX, gets the same
 * names from a small script. Display only: stored values never change here.
 */
final class ChoiceDisplay
{
    private const GROUP_NAME = 'BladeCP';

    /**
     * ClientAreaPageCart: the page variables to replace, or []. Fail-soft.
     *
     * @param array<string,mixed> $vars
     * @return array<string,mixed>
     */
    public static function cartVars(array $vars): array
    {
        try {
            $map = ChoiceLabels::displayMap(self::language($vars));
            if ($map === []) {
                return [];
            }
            [$optionIds, $optionNames] = self::groupOptions();
            if ($optionIds === []) {
                return [];
            }
            $out = [];
            if (is_array($vars['configurableoptions'] ?? null)) {
                $out['configurableoptions'] = self::translateConfigurableOptions($vars['configurableoptions'], $optionIds, $map);
            }
            if (is_array($vars['products'] ?? null)) {
                $out['products'] = self::translateCartProducts($vars['products'], $optionNames, $map);
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The configure page options of the BladeCP group, with each choice in
     * the page language. Pure.
     *
     * @param array<int|string,mixed> $options
     * @param int[] $groupOptionIds
     * @param array<string,string> $map stored name => name in the language
     * @return array<int|string,mixed>
     */
    public static function translateConfigurableOptions(array $options, array $groupOptionIds, array $map): array
    {
        foreach ($options as $i => $option) {
            if (!is_array($option) || !in_array((int) ($option['id'] ?? 0), $groupOptionIds, true)) {
                continue;
            }
            foreach (['selectedname', 'selectedoption'] as $key) {
                if (is_string($option[$key] ?? null)) {
                    $options[$i][$key] = self::relabel($option[$key], $map);
                }
            }
            foreach (is_array($option['options'] ?? null) ? $option['options'] : [] as $j => $choice) {
                if (!is_array($choice)) {
                    continue;
                }
                foreach (['name', 'nameonly', 'rawName'] as $key) {
                    if (is_string($choice[$key] ?? null)) {
                        $options[$i]['options'][$j][$key] = self::relabel($choice[$key], $map);
                    }
                }
            }
        }
        return $options;
    }

    /**
     * The option lines of the cart products that belong to the BladeCP
     * group (matched by option name), in the page language. Pure.
     *
     * @param array<int|string,mixed> $products
     * @param string[] $groupOptionNames
     * @param array<string,string> $map
     * @return array<int|string,mixed>
     */
    public static function translateCartProducts(array $products, array $groupOptionNames, array $map): array
    {
        foreach ($products as $i => $product) {
            if (!is_array($product) || !is_array($product['configoptions'] ?? null)) {
                continue;
            }
            foreach ($product['configoptions'] as $j => $line) {
                if (!is_array($line) || !in_array((string) ($line['name'] ?? ''), $groupOptionNames, true)) {
                    continue;
                }
                foreach (['option', 'optionname', 'value'] as $key) {
                    if (is_string($line[$key] ?? null)) {
                        $products[$i]['configoptions'][$j][$key] = self::relabel($line[$key], $map);
                    }
                }
            }
        }
        return $products;
    }

    /**
     * A stored name, alone or followed by its price ("Personalizado R$0,00"),
     * in the page language; anything else unchanged. Pure.
     *
     * @param array<string,string> $map
     */
    public static function relabel(string $text, array $map): string
    {
        $trimmed = trim($text);
        if (isset($map[$trimmed])) {
            return $map[$trimmed];
        }
        foreach ($map as $from => $to) {
            if (str_starts_with($trimmed, $from . ' ')) {
                return $to . substr($trimmed, strlen($from));
            }
        }
        return $text;
    }

    /**
     * ClientAreaFooterOutput on the cart: a script that keeps the order
     * summary in the page language each time WHMCS redraws it, or ''.
     *
     * @param array<string,mixed> $vars
     */
    public static function footerOutput(array $vars): string
    {
        try {
            if (!OrderFormSkin::onCart()) {
                return '';
            }
            $map = ChoiceLabels::displayMap(self::language($vars));
            if ($map === []) {
                return '';
            }
            $json = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            if (!is_string($json)) {
                return '';
            }
            return '<script>(function(){var map=' . $json . ';var root=document.getElementById("producttotal");'
                . 'if(!root||typeof MutationObserver==="undefined")return;'
                . 'function relabel(){var walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT),node;'
                . 'while((node=walker.nextNode())){var text=node.nodeValue,m=text.match(/^(\s*[^:]*:\s*)(.*?)(\s*)$/);'
                . 'if(m&&Object.prototype.hasOwnProperty.call(map,m[2])){node.nodeValue=m[1]+map[m[2]]+m[3];}'
                . 'else if(Object.prototype.hasOwnProperty.call(map,text.trim())){node.nodeValue=text.replace(text.trim(),map[text.trim()]);}}}'
                . 'var options={childList:true,subtree:true,characterData:true};'
                . 'var observer=new MutationObserver(function(){observer.disconnect();try{relabel();}finally{observer.observe(root,options);}});'
                . 'relabel();observer.observe(root,options);})();</script>';
        } catch (\Throwable) {
            return '';
        }
    }

    /** @param array<string,mixed> $vars */
    private static function language(array $vars): string
    {
        $language = $vars['language'] ?? ($_SESSION['Language'] ?? '');
        if (!is_string($language) || trim($language) === '') {
            $language = ChoiceLabels::defaultLanguage();
        }
        return strtolower(trim($language));
    }

    /**
     * Option ids and names of the BladeCP group, or two empty lists.
     *
     * @return array{0:int[],1:string[]}
     */
    private static function groupOptions(): array
    {
        if (!class_exists(\WHMCS\Database\Capsule::class)) {
            return [[], []];
        }
        $db = \WHMCS\Database\Capsule::class;
        $group = $db::table('tblproductconfiggroups')->where('name', self::GROUP_NAME)->first();
        if ($group === null) {
            return [[], []];
        }
        $ids = [];
        $names = [];
        foreach ($db::table('tblproductconfigoptions')->where('gid', (int) $group->id)->get() as $option) {
            $ids[] = (int) $option->id;
            $names[] = (string) $option->optionname;
        }
        return [$ids, $names];
    }
}
