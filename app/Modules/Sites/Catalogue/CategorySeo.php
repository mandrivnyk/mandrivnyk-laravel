<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Settings\ShopPhone;
use App\Modules\Sites\Support\StorefrontUrl;

/**
 * P-335: the text blocks production prints on nine category pages. They live in the theme
 * (`legacy/prokat/wa-data/public/shop/themes/supreme/seo-*.html`, included by `category.html:16-31`,
 * `:90-94`, `:194-205`), not in the database, and each is nailed to category NUMBERS - Webasyst's
 * `$category.id`, which is our `legacy_id`.
 *
 * **The binding is a named list ({@see self::BLOCKS}), by `legacy_id` only** - never by slug or name
 * (P-310). The texts are data in `lang/<locale>/category_seo.php`, with the source of each named
 * there; this class and the Blade partial hold no word about tents.
 *
 * **Where a block stands.** `before` goes under the heading, ahead of the subcategories and the list
 * (production: `category.html:15-32`); `after` goes under the rental price table (`:194-205`).
 * Every block is for the FIRST page of the list only (`$seo_is_first_category_page`).
 *
 * **The third place, `below-list` (P-561).** It stands right under the list of products and its page links, above the
 * category's own description and the price table. Only the comparison tables of tents (40) and sleeping bags (42)
 * stand there. **This is a deliberate departure from production**, not a fix of the port: the statement about `before`
 * above stays true of `before`, but the owner decided on 2026-10-29 that the comparison goes down under the list
 * ("відразу під списком товарів, НАД таблицею цін"), where production prints it above the list. `intro` stays on
 * top, `support` and `faq` stay in `after`.
 *
 * **What is ported and what is not.** Ported: every text of the four files the card names, in both
 * languages where production has both, with the figures that come from the tariffs of the page's
 * own products (how many are priced, the lowest rate for a day and for the weekend: legacy
 * `shopProkatCategoryHub::models()` takes the page's `$products` too). NOT ported: the comparison
 * tables and the sentences that hang on them - they are built from product FEATURES (weight, comfort
 * temperature, boot sizes, ski length, ...), parsed out of free Russian text by legacy
 * (`shopProkatCategoryHub::modelRow()`); a card of their own. Where a sentence mixed a text and such a
 * figure, the figure is left out and the rest is kept; the list is in the P-335 report.
 *
 * **Production hides the category's own description on these pages** (`category.html:122`); here it
 * stays and the block stands beside it - the card says so.
 */
final class CategorySeo
{
    /**
     * legacy_id => [slot (before, below-list or after), key in the lang file, languages production shows it in, theme file].
     * The key of a per-category text ends with the legacy_id; `winter.common` is the questions all five share.
     *
     * @var array<int, list<array{0: string, 1: string, 2: list<string>, 3: string}>>
     */
    public const BLOCKS = [
        63 => [
            ['before', 'gear.intro', ['uk', 'ru'], 'seo-landing-gear-intro.html'],
            ['after', 'gear.support', ['uk', 'ru'], 'seo-landing-gear-support.html'],
        ],
        40 => [
            ['before', 'category.40.intro', ['uk', 'ru'], 'seo-landing-category-intro.html'],
            ['below-list', 'hub.40.compare', ['uk'], 'seo-category-hub.html'],
            ['after', 'category.40.support', ['uk', 'ru'], 'seo-landing-category-support.html'],
            ['after', 'hub.40.faq', ['uk'], 'seo-category-hub.html'],
        ],
        41 => [
            ['before', 'category.41.intro', ['uk', 'ru'], 'seo-landing-category-intro.html'],
            ['after', 'category.41.support', ['uk', 'ru'], 'seo-landing-category-support.html'],
        ],
        42 => [
            ['before', 'category.42.intro', ['uk', 'ru'], 'seo-landing-category-intro.html'],
            ['below-list', 'hub.42.compare', ['uk'], 'seo-category-hub.html'],
            ['after', 'category.42.support', ['uk', 'ru'], 'seo-landing-category-support.html'],
            ['after', 'hub.42.faq', ['uk'], 'seo-category-hub.html'],
        ],
        59 => [
            ['before', 'winter.intro.59', ['uk', 'ru'], 'seo-winter-category.html'],
            ['after', 'winter.faq.59', ['uk', 'ru'], 'seo-winter-category.html'],
        ],
        61 => [
            ['before', 'winter.intro.61', ['uk', 'ru'], 'seo-winter-category.html'],
            ['after', 'winter.faq.61', ['uk', 'ru'], 'seo-winter-category.html'],
        ],
        62 => [
            ['before', 'winter.intro.62', ['uk', 'ru'], 'seo-winter-category.html'],
            ['before', 'winter.decision.62', ['uk', 'ru'], 'seo-winter-category.html'],
            ['after', 'winter.faq.62', ['uk', 'ru'], 'seo-winter-category.html'],
        ],
        103 => [
            ['before', 'winter.intro.103', ['uk', 'ru'], 'seo-winter-category.html'],
            ['after', 'winter.faq.103', ['uk', 'ru'], 'seo-winter-category.html'],
        ],
        105 => [
            ['before', 'winter.intro.105', ['uk', 'ru'], 'seo-winter-category.html'],
            ['after', 'winter.faq.105', ['uk', 'ru'], 'seo-winter-category.html'],
        ],
    ];

    /** @return list<int> the legacy ids that carry blocks, in the order the card names them */
    public static function categories(): array
    {
        return array_keys(self::BLOCKS);
    }

    /**
     * @param  ?int  $legacyId  the category's `legacy_id`; null for a category of our own
     * @param  array<int, array{prices: array{rates: ?array<int, ?int>}}>  $products  the page's products, as the controller builds them
     * @param  list<array{id: int, legacy_id: ?int, name: string, url: string}>  $subcategories  the page's subcategories (P-480): the comparison table is a row of each
     * @return array{catalogTitle: ?string, before: list<array<string, mixed>>, 'below-list': list<array<string, mixed>>, after: list<array<string, mixed>>}
     */
    public static function for(?int $legacyId, string $locale, int $page, array $products, array $subcategories = []): array
    {
        $none = ['catalogTitle' => null, 'before' => [], 'below-list' => [], 'after' => []];
        if ($legacyId === null || $page !== 1 || ! isset(self::BLOCKS[$legacyId])) {
            return $none;
        }

        $out = $none;
        $vars = self::variables($legacyId, $locale, $products);

        foreach (self::BLOCKS[$legacyId] as [$slot, $key, $locales]) {
            if (! in_array($locale, $locales, true)) {
                continue;
            }
            $block = self::block($key, $locale, $vars, $legacyId, $subcategories);
            if ($block !== null) {
                $out[$slot][] = $block;
            }
        }

        if ($legacyId === 63) {
            $out['catalogTitle'] = (string) trans('category_seo.gear.catalog_title', [], $locale);
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function variables(int $legacyId, string $locale, array $products): array
    {
        $days = [];
        $weekends = [];
        foreach ($products as $product) {
            $day = $product['prices']['rates'][1] ?? null;
            if ($day !== null && $day > 0) {
                $days[] = $day;
                $weekend = $product['prices']['rates'][2] ?? null;
                if ($weekend !== null && $weekend > 0) {
                    $weekends[] = $weekend;
                }
            }
        }

        $pickup = '';
        $nouns = trans("category_seo.winter.nouns.{$legacyId}", [], $locale);

        return [
            'count' => (string) count($days),
            'models' => self::plural(count($days), (array) trans('category_seo.models', [], $locale)),
            'day' => $days === [] ? '' : (string) min($days),
            'weekend_min' => $weekends === [] ? '' : (string) min($weekends),
            'has_models' => $days === [] ? '' : '1',
            'has_weekend' => $weekends === [] ? '' : '1',
            'acc' => is_array($nouns) ? $nouns[0] : '',
            'gen' => is_array($nouns) ? $nouns[1] : '',
            'address' => (string) trans('category_seo.pickup_address', [], $locale),
            'phone' => ShopPhone::current()->display,
            'e164' => ShopPhone::current()->e164,
            'pickup_on' => config('sites.landings.pickup') ? '1' : '',
            'locale' => $locale,
        ];
    }

    /** @param  array<string, string>  $vars */
    private static function block(string $key, string $locale, array $vars, int $legacyId, array $subcategories): ?array
    {
        $data = trans("category_seo.{$key}", [], $locale);
        if (! is_array($data)) {
            return null;
        }
        $kind = array_values(array_intersect(explode('.', $key), ['intro', 'support', 'faq', 'decision', 'compare']))[0];
        // The questions every winter category ends with.
        $isWinterFaq = str_starts_with($key, 'winter.faq.');

        if ($kind === 'faq') {
            $items = $data['items'];
            $pickup = $data['pickup'] ?? null;
            if ($isWinterFaq) {
                $common = (array) trans('category_seo.winter.common', [], $locale);
                $items = [...$items, ...$common['items']];
                $pickup = $common['pickup'];
                $vars['weekend'] = $vars['has_weekend'] === '' || $vars['has_models'] === ''
                    ? ''
                    : strtr($common['weekend'], [':weekend_min' => $vars['weekend_min'], ':day' => $vars['day']]);
            }
            // Pickup is said only when the plugin setting is on (config sites.landings.pickup, production 1).
            $vars['pickup'] = $vars['pickup_on'] !== '' && $pickup !== null ? strtr($pickup, [':address' => $vars['address']]) : '';

            return [
                'kind' => 'faq',
                'title' => $data['title'],
                'items' => array_map(fn (array $item) => [
                    self::text(self::fill($item[0], $vars), $locale),
                    self::text(self::fill($item[1], $vars), $locale),
                ], $items),
            ];
        }

        if ($kind === 'intro') {
            $lead = array_map(fn (string $p) => self::text(self::fill($p, ['live' => self::live($data, $vars, $locale)] + $vars), $locale), $data['lead']);

            return [
                'kind' => 'intro',
                'title' => $data['title'],
                'lead' => $lead,
                'factsLabel' => $data['facts_label'] ?? null,
                'facts' => $data['facts'],
                'actions' => array_map(fn (array $a) => [$a[0], self::href($a[1], $locale)], $data['actions']),
            ];
        }

        if ($kind === 'support') {
            return [
                'kind' => 'support',
                'title' => $data['title'],
                'cards' => $data['cards'],
                'expert' => $data['expert'],
                'phone' => ['display' => $vars['phone'], 'href' => 'tel:'.$vars['e164']],
                'linksLabel' => $data['links_label'],
                'links' => array_map(fn (array $l) => [$l[0], self::href($l[1], $locale)], $data['links']),
            ];
        }

        if ($kind === 'compare') {
            // P-480: the rows come from the park (CategoryComparison), the words and the columns from the lang file.
            $rows = CategoryComparison::rows($legacyId, $subcategories);
            if ($rows === []) {
                return null;
            }

            return [
                'kind' => 'compare',
                'title' => $data['title'],
                'text' => $data['text'],
                'columns' => $data['columns'],
                'head' => $data['head'],
                'weekendFrom' => $data['weekend_from'],
                'empty' => $data['empty'],
                'rows' => $rows,
            ];
        }

        // decision: a table of conditions that is the same for every visitor.
        return [
            'kind' => 'decision',
            'title' => $data['title'],
            'text' => $data['text'],
            'head' => $data['head'],
            'rows' => array_map(fn (array $row) => array_map(fn (string $cell) => self::text($cell, $locale), $row), $data['rows']),
        ];
    }

    /**
     * The sentence with the figures of the page's tariffs a winter intro may carry - said only when
     * the page has priced models (legacy `{if $seo_w_count}`).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $vars
     */
    private static function live(array $data, array $vars, string $locale): string
    {
        if (! isset($data['live']) || $vars['has_models'] === '') {
            return '';
        }
        $sentence = (string) trans("category_seo.winter.live.{$data['live']}", [], $locale);

        return strtr($sentence, [':count' => $vars['count'], ':models' => $vars['models'], ':day' => $vars['day']]);
    }

    /** @param  array<string, string>  $vars */
    private static function fill(string $text, array $vars): string
    {
        $map = [];
        foreach (['live', 'weekend', 'pickup', 'acc', 'gen', 'phone', 'e164'] as $name) {
            if (isset($vars[$name])) {
                $map[':'.$name] = $vars[$name];
            }
        }

        return strtr($text, $map);
    }

    /** @param  list<string>  $forms  one, few, many */
    private static function plural(int $n, array $forms): string
    {
        if ($n % 10 === 1 && $n % 100 !== 11) {
            return $forms[0];
        }

        return $n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? $forms[1] : $forms[2];
    }

    /** `[words](target)` is a link; everything else is escaped text. */
    private static function text(string $text, string $locale): string
    {
        $escaped = e($text);

        return (string) preg_replace_callback(
            '~\[([^\]]+)\]\(([^)\s]+)\)~u',
            fn (array $m) => '<a href="'.e(self::href(html_entity_decode($m[2]), $locale)).'">'.$m[1].'</a>',
            $escaped,
        );
    }

    /** A path, `tel:`, `category:<slug>` (a catalogue category) or `article:<key>` (a blog post of the winter pages). */
    private static function href(string $target, string $locale): string
    {
        if (str_starts_with($target, 'category:')) {
            return StorefrontUrl::catalogue($locale, 'category', substr($target, 9));
        }
        if (str_starts_with($target, 'article:')) {
            return (string) trans('category_seo.winter.articles.'.substr($target, 8), [], $locale);
        }

        return $target;
    }
}
