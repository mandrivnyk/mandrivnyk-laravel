<?php

namespace App\Modules\Sites\Seo;

/**
 * P-314: the `<title>` and the meta description of a product page and of a category page.
 *
 * A port of the legacy plugin `titlemask` (`wa-apps/shop/plugins/titlemask/lib/shopTitlemask.plugin.php`
 * of the rental shop). The masks are not read from `wa_app_settings` - those rows date from
 * February 2014 and match none of the 454 pages of the snapshot - they are written in the plugin's
 * PHP: `getUkrainianMask()` (lines 196-221) and `getRussianMask()` (223-248). They are copied here
 * word for word, never translated from one language into the other.
 *
 * **The rule has three steps** (`titleProduct()` 63-97, `titleCategory()` 128-145):
 *
 * 1. the record has its own `seo_title` / `seo_description` in the page's language - it is used;
 * 2. on a *Ukrainian* page the own value counts as absent unless it holds one of the letters
 *    `і ї є ґ` (`needsUkrainianFallback()`, 185-194): a Russian own value on a Ukrainian page
 *    gives way to the Ukrainian mask;
 * 3. otherwise the mask of the page's language.
 *
 * "Own" is PHP's `empty()`: `''` and `'0'` are empty, `' '` is not (a legacy quirk, kept).
 *
 * Besides the masks, `set()` (257-304) does three things that are ported as well: the title
 * mask is swapped for the `%product%` one when `%product_prokat%` is empty; a name that already
 * says "в Києві" gets `%product_prokat% | Mandrivnyk` instead of a second "у Києві"; a product
 * with no weekend price (`%prokat_price_2%` is null) gets a description without a price. The
 * result is trimmed and runs of whitespace collapse into one space.
 *
 * `%prokat_price_2%` is the two-day price: our `rental_tariff_tiers` row with `day = 2`, whole
 * hryvnias (the convention; the legacy value is printed without kopecks on all three products
 * the card measured).
 *
 * Not ported, because no mask that is in force uses them: `%store_name%` (it differs by language
 * in legacy and no active mask contains it), `%category_full%`, `%parent_category%`, `%count%`,
 * `%sku%`, `%feature.*%`, `%params.*%`, and the `brand` scope (the `tag` and `page` scopes are
 * {@see self::tag()} and {@see self::staticPage()}).
 *
 * Nothing here may touch the park's stock or bookings (ADR 0010): the inputs are a name, a price
 * and two strings.
 */
final class PageMeta
{
    private const UKRAINIAN_LETTERS = '/[іїєґ]/ui';

    /** @var array<string, array<string, array<string, string>>> locale => scope => type => mask */
    private const MASKS = [
        'uk' => [
            'product' => [
                'title' => '%product_prokat% у Києві | Mandrivnyk',
                'description' => 'Оренда %product_prokat%. Акція Weekend — прокат з п’ятниці до понеділка за %prokat_price_2% грн. Бронюйте онлайн або телефоном.',
            ],
            'category' => [
                'title' => '%category% — оренда у Києві | Mandrivnyk',
                'description' => '%category% в оренду у Києві. Актуальні ціни за 1–14 днів, акція Weekend, доставка по Україні та онлайн-бронювання.',
            ],
        ],
        'ru' => [
            'product' => [
                'title' => '%product_prokat% в Киеве | Mandrivnyk',
                'description' => 'Аренда %product_prokat%. Акция Weekend — прокат с пятницы до понедельника за %prokat_price_2% грн. Бронируйте онлайн или по телефону.',
            ],
            'category' => [
                'title' => '%category% — аренда в Киеве | Mandrivnyk',
                'description' => '%category% в аренду в Киеве. Актуальные цены на 1–14 дней, акция Weekend, доставка по Украине и удобное онлайн-бронирование.',
            ],
        ],
    ];

    /**
     * P-346: the `page` scope of the same plugin (`getUkrainianMask()` 211-214, `getRussianMask()` 238-241).
     * The two languages' masks of a static page differ only in the description.
     */
    private const PAGE_MASKS = [
        'uk' => ['title' => '%page% | Mandrivnyk', 'description' => '%page%. Умови оренди туристичного спорядження Mandrivnyk у Києві та доставка по Україні.'],
        'ru' => ['title' => '%page% | Mandrivnyk', 'description' => '%page%. Условия аренды туристического снаряжения Mandrivnyk в Киеве и доставка по Украине.'],
    ];

    /** The theme (see {@see self::category()}); the leading ". " is the theme's own punctuation. */
    private const THEME_SENTENCE = [
        'uk' => '. Оренда туристичного спорядження у Києві з доставкою по Україні. Ціни, характеристики та онлайн-бронювання.',
        'ru' => '. Аренда туристического снаряжения в Киеве с доставкой по Украине. Цены, характеристики и онлайн-бронирование.',
    ];

    private const THEME_PAGE = ['uk' => 'Сторінка', 'ru' => 'Страница'];

    /** Legacy `set()` 269-276 and 286-293. */
    private const NO_PRODUCT_NAME_TITLE = ['uk' => '%product% у Києві | Mandrivnyk', 'ru' => '%product% в Киеве | Mandrivnyk'];

    private const NO_PRICE_DESCRIPTION = [
        'uk' => '%product% у Києві з доставкою по Україні. Актуальна ціна, замовлення онлайн або телефоном.',
        'ru' => '%product% в Киеве с доставкой по Украине. Актуальная цена, заказ онлайн или по телефону.',
    ];

    /**
     * @param  ?int  $weekendPrice  the two-day price in whole hryvnias; null when the product has none
     * @return array{title: string, description: string}
     */
    public static function product(string $locale, string $name, ?int $weekendPrice, ?string $ownTitle, ?string $ownDescription): array
    {
        $locale = self::language($locale);
        $name = trim($name);

        $title = self::own($locale, $ownTitle);
        if ($title === null) {
            $mask = self::MASKS[$locale]['product']['title'];
            if ($name === '') {
                $mask = self::NO_PRODUCT_NAME_TITLE[$locale];
            } elseif (self::nameAlreadySaysKyiv($locale, $name)) {
                $mask = '%product_prokat% | Mandrivnyk';
            }
            $title = self::fill($mask, ['%product_prokat%' => $name, '%product%' => $name]);
        }

        $description = self::own($locale, $ownDescription);
        if ($description === null) {
            $mask = $weekendPrice === null
                ? self::NO_PRICE_DESCRIPTION[$locale]
                : self::MASKS[$locale]['product']['description'];
            $description = self::fill($mask, [
                '%product_prokat%' => $name,
                '%product%' => $name,
                '%prokat_price_2%' => $weekendPrice === null ? '' : (string) $weekendPrice,
            ]);
        }

        return ['title' => $title, 'description' => $description];
    }

    /**
     * A category page also gets the **theme's** two rules for the description (not the plugin's:
     * `wa-data/public/site/themes/supreme/index.head.html`, lines 50-65, for `$action == 'category'`):
     * a description shorter than 100 characters is followed by `. <sentence about the rental>`
     * (so an own description that already ends in a full stop ends in two), and on page 2 and
     * further it is cut to 140 characters at a word boundary and ends `— Сторінка N.`. A product
     * page has neither rule.
     *
     * @param  int  $page  1 for the first page (no `?page`)
     * @return array{title: string, description: string}
     */
    public static function category(string $locale, string $name, ?string $ownTitle, ?string $ownDescription, int $page = 1): array
    {
        $locale = self::language($locale);

        $title = self::own($locale, $ownTitle)
            ?? self::fill(self::MASKS[$locale]['category']['title'], ['%category%' => $name]);
        $description = self::own($locale, $ownDescription)
            ?? self::fill(self::MASKS[$locale]['category']['description'], ['%category%' => $name]);

        if (mb_strlen($description) < 100) {
            $description .= self::THEME_SENTENCE[$locale];
        }
        if ($page > 1) {
            $description = self::truncate($description, 140).' — '.self::THEME_PAGE[$locale].' '.$page.'.';
        }

        return ['title' => $title, 'description' => $description];
    }

    /**
     * P-344: a tag page. Unlike the product and the category it has no mask and no own value: the
     * words are in the action itself (`shopFrontendTag.action.php`, lines 22-28), once for each language,
     * and are copied here word for word. From page 2 on both end ` — сторінка N` / ` — страница N`
     * (lines 17-19; lower case, no full stop - not the theme's `— Сторінка N.` of the category).
     *
     * @return array{title: string, description: string}
     */
    public static function tag(string $locale, string $name, int $page = 1): array
    {
        $uk = self::language($locale) === 'uk';
        $part = $page > 1 ? ($uk ? ' — сторінка ' : ' — страница ').$page : '';

        return $uk
            ? ['title' => $name.' — оренда у Києві | Mandrivnyk'.$part, 'description' => $name.' в оренду у Києві. Актуальні ціни, доставка по Україні та онлайн-бронювання.'.$part]
            : ['title' => $name.' — аренда в Киеве | Mandrivnyk'.$part, 'description' => $name.' в аренду в Киеве. Актуальные цены, доставка по Украине и онлайн-бронирование.'.$part];
    }

    /**
     * P-346: a static page (`titlePage()`, plugin lines 340-352). Not the three steps of the product:
     * the plugin does not look at the letters here (`needsUkrainianFallback()` is called for the product and
     * the category only), so a Russian own value on a Ukrainian page is kept. The title is the mask's when
     * the page has no title of its own - legacy tells it by `name == title` (the framework fills an empty
     * title with the name), here `''` or equal to the name; the description is the mask's when the page's own
     * is `empty()` in PHP's sense (`''` or `'0'`).
     *
     * @return array{title: string, description: string}
     */
    public static function staticPage(string $locale, string $name, ?string $ownTitle, ?string $ownDescription): array
    {
        $locale = self::language($locale);
        $replaces = ['%page%' => $name];
        $hasTitle = $ownTitle !== null && $ownTitle !== '' && $ownTitle !== '0' && $ownTitle !== $name;
        $hasDescription = $ownDescription !== null && $ownDescription !== '' && $ownDescription !== '0';

        return [
            'title' => $hasTitle ? $ownTitle : self::fill(self::PAGE_MASKS[$locale]['title'], $replaces),
            'description' => $hasDescription ? $ownDescription : self::fill(self::PAGE_MASKS[$locale]['description'], $replaces),
        ];
    }

    /**
     * Steps 1 and 2 of the rule: the record's own value, or null when the mask must speak.
     */
    private static function own(string $locale, ?string $value): ?string
    {
        if ($value === null || $value === '' || $value === '0') {
            return null;
        }

        if ($locale === 'uk' && preg_match(self::UKRAINIAN_LETTERS, $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, string>  $replaces
     */
    private static function fill(string $mask, array $replaces): string
    {
        $value = str_replace(array_keys($replaces), array_values($replaces), $mask);

        return (string) preg_replace('/\s{2,}/u', ' ', trim($value));
    }

    private static function nameAlreadySaysKyiv(string $locale, string $name): bool
    {
        return $locale === 'uk'
            ? preg_match('/(?:у|в)\s+Києві/ui', $name) === 1
            : preg_match('/в\s+Киеве/ui', $name) === 1;
    }

    /**
     * Smarty's `truncate:$length:''` as the theme uses it: no ellipsis, a word is not broken -
     * the last partial word and the space before it go.
     */
    private static function truncate(string $text, int $length): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        $cut = (string) preg_replace('/\s+?(\S+)?$/u', '', mb_substr($text, 0, $length + 1));

        return mb_substr($cut, 0, $length);
    }

    /**
     * P-350: the edges of a description as the page prints it. Only the edges: PHP's `trim()`, the very
     * normalisation the snapshot's parser applies to a `content` attribute (`HtmlPageParser::metaContent()`);
     * a line break inside the text stays - production has 11 such descriptions. The own description of a record
     * may end in the `\r\n` of an Enter pressed in the Webasyst admin (five pages, 2026-10-18), and
     * the rule stands on the output, not on the data, so a text typed in our admin is covered too.
     * Used once, in the storefront layout, for the meta description and the social ones together.
     */
    public static function trimEdges(string $text): string
    {
        return trim($text);
    }

    /**
     * Which set of masks a page uses. Until P-678 this read «uk, or else ru», which was true while
     * there were two languages and quietly wrong the moment there were four: the German category
     * page came out titled «Zelte mieten — аренда в Киеве | Mandrivnyk». Found by running the pilot
     * and looking at the page, not by a test - every test passed, because every test asked about uk
     * or ru.
     *
     * The rule now: a language with masks of its own uses them; anything else falls to the DEFAULT
     * language, which is what the rest of a borrowed page already does (ADR 0041, P-676). de and en
     * get Ukrainian masks until somebody writes theirs - the same deal as the rest of their words.
     */
    private static function language(string $locale): string
    {
        $locale = strtolower($locale);

        foreach (array_keys(self::MASKS) as $known) {
            if (str_starts_with($locale, $known)) {
                return $known;
            }
        }

        return (string) config('locales.default');
    }
}
