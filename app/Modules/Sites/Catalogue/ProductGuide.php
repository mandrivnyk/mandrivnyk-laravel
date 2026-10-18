<?php

namespace App\Modules\Sites\Catalogue;

/**
 * P-339: the "useful guide" link under a product - which article of the blog a product page points to.
 *
 * Production's `seo-product-guide.html` picks it by a CASCADE: (1) the product's own params
 * `seo_guide_url` / `seo_guide_title`, (2) the same params of its category, (3) a substring match
 * (`stripos`) of the category's FULL path (`full_url`, every slug from the root down) against
 * `begovykh-lyzh|lyzhnykh-botinok`, then `sneg|koshek`, then `zim|lyzh|snow`, (4) when nothing matched:
 * `palat|ryukzak|spalnik`, else a default article. The fourth step has an `else`, so production gives a
 * guide to EVERY category - "no guide" does not exist.
 *
 * Steps 1 and 2 are not ported: both params are in 0 rows of `shop_product_params` and 0 of
 * `shop_category_params` (measured 2026-10-18), so they never fire in production.
 *
 * Steps 3 and 4 are NOT computed here (P-310: no matching by substring). They are expanded into the
 * named list below: every category of the catalogue (76, measured 2026-10-18 on dev; 75 of the eight
 * rental roots plus the retired root `prokat-snaryazheniya`) with the step that caught it. The path match
 * is kept as production has it - a parent's slug decides for all its children (`prokat-chekhlov-Kiev` is
 * a guide for winter hikes only because its parent has `lyzh`; `prokat-zimnikh-palatok-Kiev` is caught
 * by `zim` before `palat` is asked). A category that is not in the list (a new one) gets the default
 * article of the last step, which is what production's `else` gives a category nothing matched.
 *
 * Steps 4 are Ukrainian-only articles: the Russian page prints the same link with a note that it is in
 * Ukrainian (production: "Материал на украинском языке").
 */
final class ProductGuide
{
    public const DEFAULT = 'active-tourism';

    /**
     * Article key => [locale => [url, title]]. A key with one locale ('uk' only) is a Ukrainian-only article.
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const ARTICLES = [
        'running-skis' => [
            'uk' => ['/turistichniy-prokat-mandrivnyk/yak-pidibrati-bigovi-lizhi-ta-palitsi-za-zrostom/', 'Як підібрати бігові лижі та палиці за зростом: таблиця розмірів'],
            'ru' => ['/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/', 'Как подобрать беговые лыжи и палки по росту: таблица размеров'],
        ],
        'snowshoes-and-crampons' => [
            'uk' => ['/turistichniy-prokat-mandrivnyk/snigostupi-ta-kishki-prokat-v-karpati-pohid-winter/', 'Снігоступи чи кішки: що обрати для зимового походу в Карпати'],
            'ru' => ['/news/snegostupy-i-koshki-dlya-zimnikh-pokhodov-v-karpatakh--arenda-snaryazheniya-v-ukraine/', 'Снегоступы или кошки: что выбрать для зимнего похода в Карпаты'],
        ],
        'winter-hike-kit' => [
            'uk' => ['/turistichniy-prokat-mandrivnyk/shcho-vzyati-v-zimoviy-pokhid-u-karpati-spisok-sporyadzhennya/', 'Що взяти в зимовий похід у Карпати — список спорядження'],
            'ru' => ['/news/chto-vzyat-v-zimniy-pokhod-v-karpaty-spisok-snaryazheniya/', 'Что взять в зимний поход в Карпаты: список снаряжения'],
        ],
        'mountains-with-a-tent' => [
            'uk' => ['/turistichniy-prokat-mandrivnyk/u-gori-z-ryukzakom-ta-nametom-v-ukran-u-2025-rots-vikliki-ta-mozhlivost-v-umovakh-vonnogo-stanu/', 'у гори з рюкзаком та наметом в Україні у 2025 році: виклики та можливості в умовах воєнного стану'],
        ],
        'active-tourism' => [
            'uk' => ['/turistichniy-prokat-mandrivnyk/aktivniy-turizm-v-ukran-pokhodi-v-gori-veloprogulyanki-ta-nsh-mozhlivost/', 'Активний туризм в Україні: походи в гори, велопрогулянки та інші можливості'],
        ],
    ];

    /**
     * Article key => the slugs of the categories that lead to it, each with the production step that caught it.
     *
     * @var array<string, list<string>>
     */
    private const CATEGORIES = [
        'running-skis' => [
            'prokat-begovykh-lyzh-Kiev', // 'begovykh-lyzh' in its own slug
            'prokat-lyzhnykh-botinok-Kiev', // 'lyzhnykh-botinok' in its own slug
        ],
        'snowshoes-and-crampons' => [
            'prokat-snegostupov-kiev', // 'sneg' in its own slug
            'prokat-koshek-Kiev', // 'koshek' in its own slug
        ],
        'winter-hike-kit' => [
            'prokat-chekhlov-Kiev', // 'lyzh' only in the path above it
            'prokat-gornolyzhnogo-snaryazheniya-Kiev', // 'lyzh' in its own slug
            'prokat-gornykh-lyzh-dlya-detey', // 'lyzh' in its own slug
            'prokat-gornykh-lyzh-Kiev', // 'lyzh' in its own slug
            'prokat-gornolyzhnoy-maski-Kiev', // 'lyzh' in its own slug
            'arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev', // 'lyzh' in its own slug
            'prokat-lyzhnykh-palok-Kiev', // 'lyzh' in its own slug
            'prokat-snoubordov-Kiev', // 'lyzh' only in the path above it
            'prokat-snoubordov-dlya-detey-Kiev', // 'lyzh' only in the path above it
            'prokat-zashchity-dlya-snouborda-Kiev', // 'lyzh' only in the path above it
            'prokat-shlema-dlya-snouborda-i-lig-Kiev', // 'lyzh' only in the path above it
            'arenda-zimnego-spalnika-Kiev', // 'zim' in its own slug
            'prokat-zimnikh-palatok-Kiev', // 'zim' in its own slug
        ],
        'mountains-with-a-tent' => [
            'prokat-arenda-palatok-kiev', // 'palat' in its own slug
            'arenda-prokat-ryukzakov-kiev', // 'ryukzak' in its own slug
            'prokat-arenda-spalnikov-kiev', // 'spalnik' in its own slug
            'prokat-veloryukzakov-kiev', // 'ryukzak' in its own slug
            'prokat-germomeshkov-Kiev', // 'ryukzak' only in the path above it
            'arenda-letnego-spalnika-Kiev', // 'spalnik' in its own slug
            'prokat-kempingovykh-palatok-kiev', // 'palat' in its own slug
            'ryukzaki-na-prokat-30l', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-40-litrov', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-50-litrov', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-60-litrov', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-70-litrov', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-80-litrov', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-100-litrov', // 'ryukzak' in its own slug
            'ryukzaki-na-prokat-ot-90-litrov', // 'ryukzak' in its own slug
            'prokat-2-mestnoy-palatki', // 'palat' in its own slug
            'prokat-3-mestnih-palatok', // 'palat' in its own slug
            'prokat-4-mestnih-palatok', // 'palat' in its own slug
            'prokat-1-mestnih-palatok', // 'palat' in its own slug
            'tenty-shatry', // 'palat' only in the path above it
            'ryukzaki-na-prokat-dlya-perenoski-detey', // 'ryukzak' in its own slug
            'ryukzaki-takticheskie-na-prokat-Kyiv', // 'ryukzak' in its own slug
        ],
        'active-tourism' => [
            'prokat-snaryazheniya', // no token (else)
            'arenda-prokat-kovrikov-kiev', // no token (else)
            'prokat-trekkingovye-palki', // no token (else)
            'prokat-poncho-ot-dogdya', // no token (else)
            'prokat-gorelok', // no token (else)
            'prokat-tentov-Kiev', // no token (else)
            'prokat-kotelkov-Kiev', // no token (else)
            'prokat-bakhil', // no token (else)
            'prokat-fonarikov-v-Kieve', // no token (else)
            'prokat-shlemov-kasok', // no token (else)
            'prokat-mebeli-dlya-otdykha', // no token (else)
            'prokat-mangala-s-shampurami', // no token (else)
            'prokat-toporikov-pily-turisticheskoy-Kiev', // no token (else)
            'prokat-termosumok-kiev', // no token (else)
            'prokat-turisticheskogo-snaryazheniya-Kiev', // no token (else)
            'prokat-alpinistskogo-snaryazheniya-Kiev', // no token (else)
            'prokat-vodnogo-snaryazheniya-Kiev', // no token (else)
            'prokat-dlya-kostra-kazanki-trinoga-mangal-kotelki-gorelki', // no token (else)
            'prokat-elektroniki', // no token (else)
            'prokat-kamery', // no token (else)
            'prokat-powerbank', // no token (else)
            'prokat-solnechnoy-batarei', // no token (else)
            'prokat-ratsiy-Kiev', // no token (else)
            'arenda-igrovykh-pristavok-Kiev', // no token (else)
            'arenda-dzhoystika', // no token (else)
            'prokat-igr-dlya-pristavki-Kiev', // no token (else)
            'prokat-igr', // no token (else)
            'prokat-myachey', // no token (else)
            'prokat-plyazhnogo-inventarya', // no token (else)
            'prokat-baydarok-Kiev', // no token (else)
            'prokat-katamaranov-Kiev', // no token (else)
            'prokat-lodok-Kiev', // no token (else)
            'prokat-udochek-i-spinningov-Kiev', // no token (else)
            'prokat-ledorubov-Kiev', // no token (else)
            'prokat-stolov-dlya-kempinga-Kiev', // no token (else)
            'prokat-stulev-dlya-kempinga-Kiev', // no token (else)
            'remont-turisticheskogo-snaryazheniya', // no token (else)
        ],
    ];

    /**
     * @return array{url: string, title: string, ukrainianOnly: bool}
     */
    public static function for(?string $categorySlug, string $locale): array
    {
        $key = self::DEFAULT;
        foreach (self::CATEGORIES as $article => $slugs) {
            if ($categorySlug !== null && in_array($categorySlug, $slugs, true)) {
                $key = $article;
                break;
            }
        }

        $versions = self::ARTICLES[$key];
        // Production: `stripos($wa->locale(), 'uk') === 0` is Ukrainian, anything else is Russian.
        $wanted = $locale === 'uk' ? 'uk' : 'ru';
        $ukrainianOnly = ! isset($versions['ru']);
        [$url, $title] = $versions[$wanted] ?? $versions['uk'];

        return ['url' => $url, 'title' => $title, 'ukrainianOnly' => $ukrainianOnly];
    }

    /**
     * @return array<string, list<string>> article key => slugs (for the test that names the list)
     */
    public static function categories(): array
    {
        return self::CATEGORIES;
    }

    /**
     * @return array<string, array<string, array{0: string, 1: string}>>
     */
    public static function articles(): array
    {
        return self::ARTICLES;
    }
}
