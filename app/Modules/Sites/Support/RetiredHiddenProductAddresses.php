<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Etl\LegacyAddressKey;

/**
 * P-357: the hidden products (`status = 0`) of production that we do NOT import, and where their
 * addresses lead.
 *
 * **The rule is production's, and it is a rule, not a map.** `redirectHiddenProduct()` in
 * `legacy/prokat/wa-apps/shop/plugins/prokat/lib/shopProkat.plugin.php` (lines 881-893): a product
 * whose status is 0 answers 301 to its own category (`categoryUrl()`, lines 898-908, which gives
 * nothing for a category that is not active), and with no category - or a category that gives no
 * address - to the catalogue root `CATALOG_CATEGORY` (`shopProkatLegacyRedirect.class.php`, line 11).
 * It is called from `frontendProductV2()` (`shopProkatPluginV2Trait.class.php`, line 64). The rule for
 * the products WE HAVE is `ProductController::retired()`; this class is the same rule for the ones
 * we do not.
 *
 * **Why a list.** Of 333 hidden products 39 are imported (P-46); the other 294 are not rental
 * products (292 lie in a category that is not active, 2 have none), so they are not imported - but
 * their addresses are still indexed and production answers them with a 301. A named list "legacy
 * slug => category slug" is the mechanism of P-317 / P-318 / P-319 / P-345.
 *
 * **A set of slugs and a rule, not a map (P-365).** All 294 led to ONE target, the catalogue root,
 * and a column holding one value looks like data that differs - inviting the next reader to "fix"
 * one of them. So the frozen block is {@see self::SLUGS} (the set) and {@see self::OWN_CATEGORY}
 * (slug => category, for a hidden product whose category is active AND answers 200 here; EMPTY
 * today: measured 2026-10-18, of the 294 none has an active category - 2 have none, 292 have an
 * inactive one - and legacy gives no address for an inactive one, `categoryUrl()`). The target is
 * the rule, written once in {@see self::targetFor()}: own category when named, else the root.
 * The ability stays: a hidden product WITH an active category goes to its own, held by test.
 *
 * **Collected ONCE from the legacy data, never typed**: `php artisan sites:hidden-products:collect
 * --write` (`SitesHiddenProductsCollectCommand`) reads the legacy database and our catalogue,
 * applies the rule above, and rewrites the block between the two markers - in the same two-part
 * form. Nothing in it was edited by hand; to refresh it, run the command again. An own category is
 * a category that exists in OUR catalogue and answers 200 (the command asks the storefront for
 * each one); `sites:hidden-products:verify` asks every address again, and
 * `HiddenProductAddressesTest` holds the targets against the production snapshot.
 *
 * Looked up by legacy's key ({@see LegacyAddressKey}), which is the key of the list and changes
 * nothing in the address asked.
 *
 * Not carried over: the exception for a signed-in user with the `backend` right (line 883). The
 * admin has no "view on the site" link (measured 2026-10-18), so the manager never arrives at a
 * storefront product address from the panel, and the exception would guard a path nobody walks.
 * Skipped on purpose.
 */
final class RetiredHiddenProductAddresses
{
    /** Day the list was collected from the legacy data. */
    public const COLLECTED = '2026-10-18';

    // BEGIN LIST (written by sites:hidden-products:collect)
    private const SLUGS = [
        'craft-1905332-termobele-Active-Baselayer-Set-Men',
        'termobele-craft-active-multi-2-pack-colorblocking-men-1901654',
        'craft-1903729-active-multi-set-men',
        'termobele-craft-warm-multi-2-pack-men-1900262-komplekt',
        'craft-warm-multi-Set-women-1903779',
        'termobele-craft-active-multi-2-pack-colorblocking-women-1901653-9920',
        'termobele-Craft-Active-Baselayer-Set-Women-1905331',
        'craft-craft-mix-and-match-pants-junior',
        'detskoe-termobele-Craft-Mix-and-Match-LS-Junior-1904518',
        'craft-active-multi-2-pack-junior-1901662-2474-9656-2330-2399-detskoe-termobele',
        'craft-active-multi-2-pack-junior-1901662-2474-9656-2330-2399-detskoe-termobele-1',
        'termobele-craft-Active-Extreme-Crewneck-190983',
        'craft-pro-zero-knicker',
        'termobele-craft-active-long-underpants-197010-4395',
        'termobele-craft-active-extreme-underpants-190985',
        'zhenskie-losiny-termobele-craft-active-long-underpants-women-199899',
        'termobele-craft-active-extreme-crewneck-women-190987',
        'termobele-craft-Active-Extreme-Roundneck-Long-Sleeve-1900254',
        'termobele-craft-warm-wool-crew-neck-w',
        'craft-warm-wool-crew-neck-men',
        'craft-pro-warm-wool-crew-neck-wmn',
        'termobele-zhenskoe-craft-warm-crewneck-women-1901632',
        'termobele-craft-warm-knicker-men-1901639',
        'termofutbolka-craft-active-comfort-rn-ls-m',
        'termoshtany-craft-active-comfort-pants-w',
        'termoshtany-craft-active-comfort-pants-m-1903717',
        'termofutbolka-craft-active-comfort-1903714',
        'termobele-Craft-1904482-Wool-Comfort-LS-Woman-1904482',
        'Craft-Wool-Comfort-LS-Men-1904486',
        'termobele-Craf-Warm-Wool-Comfort-Pants-Woman-1904484',
        'craft-Warm-Wool-Comfort-Pants-Men-1904488',
        'termobele-Craft-1905341-Wool-Comfort-2-CN-LS-Woman',
        'termobele-Craf-Warm-Wool-Comfort-2-Pants-Woman-1905343',
        'Craft-Wool-Comfort-2-Crewneck-LS-Men-1905344',
        'craft-Warm-Wool-Comfort-2-Pants-Men-1905346',
        'termofutbolka-craft-active-comfort-rn-ls-m-1',
        'termobele-craft-active-intensity-pants-1905340',
        'termobele-craft-warm-cewneck-1901637',
        'zhenskoe-termobele-craft-active-intensity-crewneck-long-sleeve-women-1905333',
        'zhenskie-losiny-termobele-craft-Active-Intensity-Pants-Women-1905336',
        'craft-active-extreme-face-protector-unisex-1903083',
        'craft-active-extreme-2-face-protector-1904513',
        'craft-active-extreme-2-face-protector-1904513-1',
        'Craft-Be-Active-Glove-Liner-199042',
        'craft-Active--WS-Skall-Hat-1902341',
        'shapka-craft-light-thermal-hat-1902362',
        'craft-vjazanaja-shapka-alpaine-inge-hat-1900370',
        'craft-vjazanaja-shapka-aa-base-hat-1900971',
        'termonoski-craft-warm-alpine-sock-1900742',
        'termonoski-craft-cool-alpine-sock-1900744',
        'termonoski-craft-warm-xc-skiing-sock-1900741',
        'termonoski-craft-cool-training-2-pack-shaftless-sock-1903429',
        'termonoski-COOL-TRAINING-2-PACK-SOCK-1903427',
        'termonoski-craft-warm-wool-liner-sock-1901666',
        'termonoski-craft-warm-wool-terry-sock-1901667',
        'baff-neck-tube-1904092',
        'Termonoski-Lasting-SCK',
        'termonoski-lasting-sck',
        'termonoski-lasting-CXS',
        'termonoski-lasting-oli',
        'termonoski-lasting-sci',
        'termonoski-lasting-snb',
        'termonoski-lasting-sua',
        'termonoski-lasting-SKG',
        'termonoski-lasting-TWP',
        'termonoski-lasting-SBP',
        'termonoski-lasting-TXC',
        'termonoski-lasting-rnb',
        'termonoski-lasting-CMH',
        'termonoski-lasting-ITU',
        'termonoski-lasting-Golem',
        'termonoski-lasting-KNT',
        'termonoski-lasting-TKS',
        'termonoski-lasting-TKH',
        'termonoski-lasting-hmd',
        'Termonoski-Lasting-WLS',
        'Termonoski-Lasting-TCA',
        'termonoski-lasting-wks',
        'termonoski-lasting-DCA',
        'Termonoski-Lasting-TKA',
        'termonoski-lasting-tcc',
        'Termonoski-Lasting-TKC',
        'termonoski-lasting-treking-htv',
        'termonoski-lasting-THC',
        'termonoski-lasting-WHI',
        'Termonoski-Lasting-TWW',
        'termonoski-lasting-TRP',
        'termonoski-lasting-TRD',
        'termonoski-lasting-ARB',
        'termonoski-lasting-SBB',
        'termonoski-lasting-skiing-swh',
        'termonoski-lasting-acn',
        'Termonoski-Lasting-RTF',
        'termonoski-lasting-RPC',
        'termonoski-lasting-TSS',
        'termonoski-lasting-AMA',
        'termonoski-lasting-treking-itl',
        'termonoski-lasting-CXL',
        'termonoski-detskie-lasting-wja',
        'termonoski-lasting-hma',
        'Termonoski-Lasting-WSM',
        'termonoski-lasting-sck-1',
        'termonoski-lasting-tra',
        'termonoski-lasting-SJG',
        'termonoski-lasting-TJC',
        'termonoski-lasting-detskie-skiing-sjw',
        'termonoski-lasting-detskie-skiing-sjw-1',
        'termonoski-lasting-detskie-skiing-sjs',
        'termonoski-lasting-sob',
        'termonoski-lasting-detskie-skiing-sjw-2',
        'termonoski-lasting-detskie-skiing-sjw-1-1',
        'termonoski-lasting-detskie-TJD',
        'termonoski-lasting-detskie-treking-junior-tjm',
        'termonoski-lasting-detskie-skiing-sjl',
        'termonoski-lasting-sjp',
        'termonoski-lasting-treking-junior-tja',
        'termonoski-lasting-SJT',
        'Termonoski-Lasting-SWN',
        'Termonoski-Lasting-SWI',
        'termonoski-lasting-skiing-swc',
        'termonoski-lasting-skiing-sdd',
        'termonoski-lasting-skiing-sdf',
        'kama-vjazanaja-shapka-a02',
        'kama-vjazanaja-shapka-a11',
        'kama-shapka-a41',
        'kama-shapka-a53',
        'kama-shapka-a42',
        'kama-vjazanaja-shapka-a82',
        'shapka-Kama-B13',
        'kama-shapka-kw58',
        'kama-vjazanaja-shapka-a12',
        'kama-vjazanaja-shapka-a84',
        'kama-shapka-aw13',
        'kama-vjazanaja-shapka-a77',
        'termokofta-dlya-devochki-Bilochka',
        'termoshtani-dlya-devochki-Myshka',
        'komplekt-termobelya-Bilochka-Myshka',
        'komplekt-termobelya-Zajchyk-Vovchyk',
        'termokofta-dlya-malchikov-Zajchyk',
        'termoshtani-dlya-malchikov-Vovchyk',
        'termoshtany-turbat-ivor',
        'termoshtany-turbat-ivor-2',
        'termofutbolka-turbat-menchul',
        'termofutbolka-turbat-menchul-2',
        'komplekt-termobel-ya-turbat-menchul-ivor-2',
        'komplekt-termobel-ya-turbat-menchul-ivor',
        'termofutbolka-turbat-tempa',
        'termofutbolka-turbat-tempa-2',
        'termoshtany-turbat-strymba',
        'termoshtany-turbat-strymba-2',
        'komplekt-termobel-ya-turbat-tempa-strymba',
        'komplekt-termobel-ya-turbat-tempa-strymba-2',
        'termofutbolka-turbat-Mika',
        'termoshtany-turbat-Mare',
        'termofutbolka-turbat-mika-mare',
        'termoshtany-turbat-Bert',
        'termokofta-turbat-Topas',
        'termobelie-komplekt-turbat-topas-bert',
        'termobele-x-bionic-invent-man-pants-long-I20271',
        'termobele-x-bionic-invent-man-shirt-long-sleeves-roundneck-I20270',
        'termobele-x-bionic-invent-woman-pants-long-i20273',
        'termobele-x-bionic-invent-lady-shirt-long-sleeves-i20272',
        'termobele-x-bionic-trekking-man-boxer-shorts-I20152',
        'kurtka-men-alpine-pro-tatar-MJCD082',
        'kurtka-men-alpine-pro-aled-MJCD076',
        'alpine-pro-elleno-women-kurtka',
        'Pietro-Junior-blue',
        'Dorea-Junior-overal-KJCB016-blue',
        'dorea-junior-overal-KOTD001-tender-shoots',
        'dorea-junior-overal-kotd001-coral',
        'dorea-junior-overal-kjcb016-Boysenberry',
        'pietro-junior-overal-lime',
        'pietro-junior-overal-raspberry',
        'alpine-pro-elleno-women-kurtka-blue',
        'alpine-pro-elleno-women-kurtka-white',
        'lyjnye-shtany-women-AlpinePro-Tatiana-LPAB037',
        'lyjnye-shtany-men-Alpine-Pro-Itira-MPAB034',
        'kurtka-trimm-ghost',
        'kurtka-trimm-zircone',
        'trimm-burda',
        'lignie-shtani-Trimm ELL-2 ',
        'lignie-shtani-trimm-Narrow',
        '-maska-detskaya-alpine-pro-tomba-kgsb008',
        'maska-bolle-mojo-shiny-black-citrus',
        'maska-bolle-carve-shiny-white-vermillon-gun',
        'maska-mojo-shiny-white-vermillon',
        'maska-bolle-shiny-black-citrus-gun',
        'chekhol-dlya-snouborda-travel-extreme-rider',
        'maska-bolle-carve-shiny-black-vermillon-gun',
        'chekhol-na-kolesikakh-dlya-lyzhsnouborda-powder-zhestkiy-165-i-180-sm-',
        'maska-bolle-mojo-shiny-black-vermillon-1',
        'zhenskie-vyazanye-varezhki-oakley-women-lima-mittens-art-84111',
        'zhenskaya-vyazanaya-shapka-oakley-women-lima-beanie-art-81440',
        'termofutbolka-merinowool-lasting-ata',
        '-termoshtany-zhenskie-ataka',
        'termofutbolka-mtd',
        'termofutbolka-unisex-mtk',
        'termofutbolka-zhenskaya-atala',
        'termofutbolka-unisex-btd',
        'termoshtany-zhenskie-aura',
        'balaklava-kupity-kiev-alpine-pro-balaclava',
        'balaklava-detskaya-zimnyaya-kupity-lasting-dox',
        'balaklava-detskaya-zimnyaya-kupity-lasting-DUK',
        'perchatki-reusch-snowmaster-4201125',
        'perchatki-flisovye-alpine-pro-herix-UGLF005',
        'perchatki-detskie-sherstyanye-kama-kids-knitted-gloves',
        'perchatki-sherstyanye-kama-knitted-gloves-R07',
        'perchatki-sherstyanye-kama-knitted-gloves-r01',
        'perchatki-detskie-sherstyanye-kama-kids-knitted-gloves-RB10',
        'zhenskie-perchatki-dlya-lyzh-loap-viola-v02n',
        'termokolgotki-norveg-multifunctional',
        'begovye-lyzhi-ISG-STEP--kupity-Kiev-Ukraine',
        'begovye-lyzhi-isg-wax--kupity-kiev-ukraine',
        'zhenskie-botinki-dlya-begovykh-lyzh-isg-sport-509-klapan',
        'botinki-dlya-begovih-lyzh-kupity-kiev-ukraine-isg-sport-509-klapan',
        'bodi-na-knopkakh-norveg-soft-art-4sub04l',
        'termoshtany-zhenskie-fida',
        '-termoshtany-muzhskie-msp',
        'termoshtany-muzhskie-jwp',
        'termoshtany-muzhskie-ateo',
        'bakhily-expedition',
        'snegostupy-tramp-active-tra-002',
        'krepleniya-dlya-begovykh-lyzh-isg-salomon-atomic',
        'palki-dlya-begovykh-lyzh-isg-x-trail',
        'palki-dlya-begovih-lyzh-kupity-Kiev-Ukraine-ISG-100-steklovolokno',
        'travel-extreme-sumka-dlya-botinok',
        'full-zip-micro-fleece-jacket-woman-1904594',
        'craft-light-weight-stretch-pullover-1900927',
        'flis-craft-shift-pullover-men-194209',
        'flisovye-shtany-craft-flex-straight-pant-wmn-193875',
        'bryuki-zhenskie-warmpeace-medusa-womens-trekking',
        'flisovaya-muzhskaya-kurtka-regatta-',
        'flisovyy-muzhskoy-dzhemper-alpine-pro-kier',
        'flisovaya-detskaya-kurtka-alpine-pro-elkini',
        'flisovaya-zhenskaya-kofta-alpine-pro-elkie',
        'flisovaya-muzhskaya-kofta-alpine-pro-elk',
        'flis-detskiy-turbat-synychka-2',
        'balaklava-flisovaya-turbat-vovk',
        'shapka-turbat-malamut',
        'shapka-turbat-Lys',
        'shapka-turbat-Rys',
        'flisovye-perchatki-turbat-tataruka-100',
        'flisovye-perchatki-turbat-tataruka-200',
        'pila-turisticheskaya-tsepnaya-turbat-tartak',
        'remen-turbat-krajka-110',
        'remen-turbat-krajka-110-1',
        'ryukzak-terra-incognita-aspect-20_1',
        'ryukzak-terra-incognita-aspect-25',
        'ryukzak-neve-crosscountry-20_1',
        'ryukzak-terra-incognita-mountain-100',
        'ryukzak-terra-incognita-mountain-50',
        'ryukzak-terra-incognita-rango-55',
        'ryukzak-terra-incognita-rango-75',
        'ryukzak-neve-tornado-50-S',
        'ryukzak-neve-sherpa-100',
        'ryukzak-neve-galaxy-95',
        'ryukzak-neve-galaxy-75',
        'ryukzak-neve-galaxy-60',
        'rukzak-travel-extreme-denali-55',
        'ryukzak-turisticheskiy-osprey-kestrel-38',
        'palatka-ultralegkaya-terra-incognita-ligera-2',
        'palatka-tramp-nishe-3-v2',
        'palatka-tramp-cloud-2-si',
        'palatka-tramp-air-1-si',
        'tent-travel-extreme-aura',
        'Tent-SOL-Green',
        'palatka-tent-odnosloynaya-sol-fisher',
        'trekkingovye-palki-tramp-Scout-140',
        'trekkingovye-palki-tramp-Trail-140',
        'trekingovye-palki-tramp-zero-gravity-carbon-para',
        'trekkingovye-palki-tramp-Guide-135',
        'trekkingovye-palki-tramp-Route-34',
        'nakonechnik-dlya-trekkingovykh-palok-tramp-para',
        'nasadka-kolpachok-dlya-trekkingovykh-palok-tramp-para',
        'kreleniya-fast-lock-16mm-dlya-trekkingovykh-palok-tramp-para',
        'kreleniya-fast-lock-18mm-dlya-trekkingovykh-palok-tramp-para',
        'palki-dlya-skandinavskoy-khodby-tramp-compact-para',
        'palki-dlya-skandinavskoy-khodby-tramp-FITNESS-para',
        'nasadka-kolpachok-dlya-palok-tramp-skandinavskaya-hodyba-para',
        'nasadka-kolpachok-usilennaya-dlya-palok-tramp-skandinavskaya-hodyba-para',
        'nasadka-kolpachok-s-shipami-dlya-palok-tramp-skandinavskaya-hodyba-para',
        'temlyak-dlya-palok-tramp-fitness-para',
        'temlyak-dlya-palok-tramp-Flash-para',
        'palki-dlya-skandinavskoy-khodby-tramp-Flash-para',
        'spalnik-kokon-terra-incognita-Pharaon-Evo-200',
        'spalnik-kokon-terra-incognita-pharaon-evo-300',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-200',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-300',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-200-wide',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-300-wide',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-400-Wide',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-200-JR',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-300-JR',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-campo-300',
    ];

    private const OWN_CATEGORY = [
    ];
    // END LIST


    /** @var array<string, string>|null key => legacy slug */
    private static ?array $byKey = null;

    /** @var array{0: list<string>, 1: array<string, string>}|null slugs and own categories put in place of the frozen ones */
    private static ?array $fake = null;

    /**
     * The category slug a hidden product's retired address leads to, or null when the slug is not on
     * the list. THE RULE, once: the product's own category when the list names one for it, else the
     * catalogue root. Today the list names none ({@see self::OWN_CATEGORY} is empty), so every
     * address leads to the root; the ability stays, and `HiddenProductAddressesTest` holds it.
     */
    public static function targetFor(string $slug): ?string
    {
        $key = LegacyAddressKey::of($slug);
        $listed = $key === '' ? null : (self::index()[$key] ?? null);

        return $listed === null ? null : (self::data()[1][$listed] ?? self::root());
    }

    /** @return array<string, string> legacy slug => category slug (the rule applied to every slug of the set) */
    public static function all(): array
    {
        [$slugs, $own] = self::data();
        $all = [];
        foreach ($slugs as $slug) {
            $all[$slug] = $own[$slug] ?? self::root();
        }

        return $all;
    }

    /**
     * For tests only: put a set of slugs and the own categories in place of the frozen ones, so the
     * ability the list does not use today (a hidden product WITH an active category goes to its own)
     * can be held without a live example. `null` puts the frozen data back.
     *
     * @param  list<string>|null  $slugs
     * @param  array<string, string>  $own  slug => category slug
     */
    public static function fake(?array $slugs, array $own = []): void
    {
        self::$fake = $slugs === null ? null : [$slugs, $own];
        self::$byKey = null;
    }

    /** @return array{0: list<string>, 1: array<string, string>} */
    private static function data(): array
    {
        return self::$fake ?? [self::SLUGS, self::OWN_CATEGORY];
    }

    private static function root(): string
    {
        return (string) config('sites.prokat.retired_categories_target');
    }

    /** @return array<string, string> key => legacy slug */
    private static function index(): array
    {
        if (self::$byKey === null) {
            self::$byKey = [];
            foreach (self::data()[0] as $slug) {
                self::$byKey[LegacyAddressKey::of($slug)] = $slug;
            }
        }

        return self::$byKey;
    }
}
