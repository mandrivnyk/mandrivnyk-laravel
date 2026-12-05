<?php

namespace Tests\Support\Sites;

/**
 * P-657, ADR 0034: the storefront's look is a SET of plain files, not one.
 *
 * Every test that used to read `public/css/storefront.css` and say «the rule is written» asks here instead,
 * and the sentence it proves is unchanged: the rule is written in the storefront's look. Which of the five
 * files holds it is a question about readability, and no test should have an opinion about it - a rule moved
 * from one file of the set to another must not redden anything.
 *
 * ORDER matters here as it does in the frame: this is the look as the cascade sees it, so a test that reads
 * the last definition of a property gets the one the browser gets.
 */
final class StorefrontLook
{
    /** The set, in the order partials/stylesheets.blade.php links it. Add a file here and in the partial. */
    public const SHEETS = [
        'storefront.css',
        'storefront-catalogue.css',
        'storefront-cart.css',
        'storefront-nav.css',
        'storefront-solar.css',
    ];

    /** @return list<string> absolute paths, in link order */
    public static function paths(): array
    {
        return array_map(fn (string $sheet): string => base_path('public/css/'.$sheet), self::SHEETS);
    }

    /** The whole look, the files joined in link order. */
    public static function css(): string
    {
        return implode("\n", array_map(fn (string $path): string => (string) file_get_contents($path), self::paths()));
    }

    /** The look with every comment taken out: for tests that count or read RULES, where a comment lies. */
    public static function rules(): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', self::css());
    }
}
