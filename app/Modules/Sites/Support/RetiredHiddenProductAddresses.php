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
 * **Collected ONCE from the legacy data, never typed**: `php artisan sites:hidden-products:collect
 * --write` (`SitesHiddenProductsCollectCommand`) reads the legacy database and our catalogue,
 * applies the rule above, and rewrites the block between the two markers. Nothing in it was edited
 * by hand; to refresh it, run the command again. Every target is a category that exists in OUR
 * catalogue and answers 200 (the command asks the storefront for each one), else the catalogue
 * root; `sites:hidden-products:verify` asks every address again, and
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
    private const LIST = [
        'craft-1905332-termobele-Active-Baselayer-Set-Men' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-active-multi-2-pack-colorblocking-men-1901654' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-1903729-active-multi-set-men' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-warm-multi-2-pack-men-1900262-komplekt' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-warm-multi-Set-women-1903779' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-active-multi-2-pack-colorblocking-women-1901653-9920' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-Craft-Active-Baselayer-Set-Women-1905331' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-craft-mix-and-match-pants-junior' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'detskoe-termobele-Craft-Mix-and-Match-LS-Junior-1904518' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-active-multi-2-pack-junior-1901662-2474-9656-2330-2399-detskoe-termobele' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-active-multi-2-pack-junior-1901662-2474-9656-2330-2399-detskoe-termobele-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-Active-Extreme-Crewneck-190983' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-pro-zero-knicker' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-active-long-underpants-197010-4395' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-active-extreme-underpants-190985' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskie-losiny-termobele-craft-active-long-underpants-women-199899' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-active-extreme-crewneck-women-190987' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-Active-Extreme-Roundneck-Long-Sleeve-1900254' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-warm-wool-crew-neck-w' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-warm-wool-crew-neck-men' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-pro-warm-wool-crew-neck-wmn' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-zhenskoe-craft-warm-crewneck-women-1901632' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-warm-knicker-men-1901639' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-craft-active-comfort-rn-ls-m' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-craft-active-comfort-pants-w' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-craft-active-comfort-pants-m-1903717' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-craft-active-comfort-1903714' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-Craft-1904482-Wool-Comfort-LS-Woman-1904482' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Craft-Wool-Comfort-LS-Men-1904486' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-Craf-Warm-Wool-Comfort-Pants-Woman-1904484' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-Warm-Wool-Comfort-Pants-Men-1904488' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-Craft-1905341-Wool-Comfort-2-CN-LS-Woman' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-Craf-Warm-Wool-Comfort-2-Pants-Woman-1905343' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Craft-Wool-Comfort-2-Crewneck-LS-Men-1905344' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-Warm-Wool-Comfort-2-Pants-Men-1905346' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-craft-active-comfort-rn-ls-m-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-active-intensity-pants-1905340' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-craft-warm-cewneck-1901637' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskoe-termobele-craft-active-intensity-crewneck-long-sleeve-women-1905333' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskie-losiny-termobele-craft-Active-Intensity-Pants-Women-1905336' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-active-extreme-face-protector-unisex-1903083' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-active-extreme-2-face-protector-1904513' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-active-extreme-2-face-protector-1904513-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Craft-Be-Active-Glove-Liner-199042' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-Active--WS-Skall-Hat-1902341' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'shapka-craft-light-thermal-hat-1902362' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-vjazanaja-shapka-alpaine-inge-hat-1900370' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-vjazanaja-shapka-aa-base-hat-1900971' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-craft-warm-alpine-sock-1900742' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-craft-cool-alpine-sock-1900744' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-craft-warm-xc-skiing-sock-1900741' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-craft-cool-training-2-pack-shaftless-sock-1903429' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-COOL-TRAINING-2-PACK-SOCK-1903427' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-craft-warm-wool-liner-sock-1901666' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-craft-warm-wool-terry-sock-1901667' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'baff-neck-tube-1904092' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-SCK' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-sck' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-CXS' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-oli' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-sci' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-snb' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-sua' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-SKG' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TWP' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-SBP' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TXC' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-rnb' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-CMH' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-ITU' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-Golem' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-KNT' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TKS' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TKH' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-hmd' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-WLS' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-TCA' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-wks' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-DCA' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-TKA' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-tcc' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-TKC' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-treking-htv' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-THC' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-WHI' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-TWW' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TRP' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TRD' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-ARB' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-SBB' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-skiing-swh' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-acn' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-RTF' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-RPC' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TSS' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-AMA' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-treking-itl' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-CXL' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-detskie-lasting-wja' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-hma' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-WSM' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-sck-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-tra' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-SJG' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-TJC' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-skiing-sjw' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-skiing-sjw-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-skiing-sjs' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-sob' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-skiing-sjw-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-skiing-sjw-1-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-TJD' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-treking-junior-tjm' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-detskie-skiing-sjl' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-sjp' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-treking-junior-tja' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-SJT' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-SWN' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Termonoski-Lasting-SWI' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-skiing-swc' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-skiing-sdd' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termonoski-lasting-skiing-sdf' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-vjazanaja-shapka-a02' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-vjazanaja-shapka-a11' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-shapka-a41' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-shapka-a53' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-shapka-a42' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-vjazanaja-shapka-a82' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'shapka-Kama-B13' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-shapka-kw58' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-vjazanaja-shapka-a12' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-vjazanaja-shapka-a84' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-shapka-aw13' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kama-vjazanaja-shapka-a77' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termokofta-dlya-devochki-Bilochka' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtani-dlya-devochki-Myshka' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'komplekt-termobelya-Bilochka-Myshka' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'komplekt-termobelya-Zajchyk-Vovchyk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termokofta-dlya-malchikov-Zajchyk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtani-dlya-malchikov-Vovchyk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-turbat-ivor' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-turbat-ivor-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-turbat-menchul' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-turbat-menchul-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'komplekt-termobel-ya-turbat-menchul-ivor-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'komplekt-termobel-ya-turbat-menchul-ivor' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-turbat-tempa' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-turbat-tempa-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-turbat-strymba' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-turbat-strymba-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'komplekt-termobel-ya-turbat-tempa-strymba' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'komplekt-termobel-ya-turbat-tempa-strymba-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-turbat-Mika' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-turbat-Mare' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-turbat-mika-mare' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-turbat-Bert' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termokofta-turbat-Topas' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobelie-komplekt-turbat-topas-bert' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-x-bionic-invent-man-pants-long-I20271' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-x-bionic-invent-man-shirt-long-sleeves-roundneck-I20270' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-x-bionic-invent-woman-pants-long-i20273' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-x-bionic-invent-lady-shirt-long-sleeves-i20272' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termobele-x-bionic-trekking-man-boxer-shorts-I20152' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kurtka-men-alpine-pro-tatar-MJCD082' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kurtka-men-alpine-pro-aled-MJCD076' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'alpine-pro-elleno-women-kurtka' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Pietro-Junior-blue' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Dorea-Junior-overal-KJCB016-blue' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'dorea-junior-overal-KOTD001-tender-shoots' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'dorea-junior-overal-kotd001-coral' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'dorea-junior-overal-kjcb016-Boysenberry' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'pietro-junior-overal-lime' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'pietro-junior-overal-raspberry' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'alpine-pro-elleno-women-kurtka-blue' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'alpine-pro-elleno-women-kurtka-white' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'lyjnye-shtany-women-AlpinePro-Tatiana-LPAB037' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'lyjnye-shtany-men-Alpine-Pro-Itira-MPAB034' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kurtka-trimm-ghost' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kurtka-trimm-zircone' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'trimm-burda' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'lignie-shtani-Trimm ELL-2 ' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'lignie-shtani-trimm-Narrow' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        '-maska-detskaya-alpine-pro-tomba-kgsb008' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'maska-bolle-mojo-shiny-black-citrus' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'maska-bolle-carve-shiny-white-vermillon-gun' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'maska-mojo-shiny-white-vermillon' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'maska-bolle-shiny-black-citrus-gun' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'chekhol-dlya-snouborda-travel-extreme-rider' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'maska-bolle-carve-shiny-black-vermillon-gun' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'chekhol-na-kolesikakh-dlya-lyzhsnouborda-powder-zhestkiy-165-i-180-sm-' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'maska-bolle-mojo-shiny-black-vermillon-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskie-vyazanye-varezhki-oakley-women-lima-mittens-art-84111' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskaya-vyazanaya-shapka-oakley-women-lima-beanie-art-81440' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-merinowool-lasting-ata' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        '-termoshtany-zhenskie-ataka' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-mtd' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-unisex-mtk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-zhenskaya-atala' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termofutbolka-unisex-btd' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-zhenskie-aura' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'balaklava-kupity-kiev-alpine-pro-balaclava' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'balaklava-detskaya-zimnyaya-kupity-lasting-dox' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'balaklava-detskaya-zimnyaya-kupity-lasting-DUK' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'perchatki-reusch-snowmaster-4201125' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'perchatki-flisovye-alpine-pro-herix-UGLF005' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'perchatki-detskie-sherstyanye-kama-kids-knitted-gloves' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'perchatki-sherstyanye-kama-knitted-gloves-R07' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'perchatki-sherstyanye-kama-knitted-gloves-r01' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'perchatki-detskie-sherstyanye-kama-kids-knitted-gloves-RB10' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskie-perchatki-dlya-lyzh-loap-viola-v02n' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termokolgotki-norveg-multifunctional' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'begovye-lyzhi-ISG-STEP--kupity-Kiev-Ukraine' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'begovye-lyzhi-isg-wax--kupity-kiev-ukraine' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'zhenskie-botinki-dlya-begovykh-lyzh-isg-sport-509-klapan' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'botinki-dlya-begovih-lyzh-kupity-kiev-ukraine-isg-sport-509-klapan' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'bodi-na-knopkakh-norveg-soft-art-4sub04l' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-zhenskie-fida' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        '-termoshtany-muzhskie-msp' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-muzhskie-jwp' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'termoshtany-muzhskie-ateo' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'bakhily-expedition' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'snegostupy-tramp-active-tra-002' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'krepleniya-dlya-begovykh-lyzh-isg-salomon-atomic' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palki-dlya-begovykh-lyzh-isg-x-trail' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palki-dlya-begovih-lyzh-kupity-Kiev-Ukraine-ISG-100-steklovolokno' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'travel-extreme-sumka-dlya-botinok' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'full-zip-micro-fleece-jacket-woman-1904594' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'craft-light-weight-stretch-pullover-1900927' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flis-craft-shift-pullover-men-194209' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovye-shtany-craft-flex-straight-pant-wmn-193875' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'bryuki-zhenskie-warmpeace-medusa-womens-trekking' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovaya-muzhskaya-kurtka-regatta-' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovyy-muzhskoy-dzhemper-alpine-pro-kier' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovaya-detskaya-kurtka-alpine-pro-elkini' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovaya-zhenskaya-kofta-alpine-pro-elkie' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovaya-muzhskaya-kofta-alpine-pro-elk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flis-detskiy-turbat-synychka-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'balaklava-flisovaya-turbat-vovk' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'shapka-turbat-malamut' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'shapka-turbat-Lys' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'shapka-turbat-Rys' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovye-perchatki-turbat-tataruka-100' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'flisovye-perchatki-turbat-tataruka-200' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'pila-turisticheskaya-tsepnaya-turbat-tartak' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'remen-turbat-krajka-110' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'remen-turbat-krajka-110-1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-terra-incognita-aspect-20_1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-terra-incognita-aspect-25' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-neve-crosscountry-20_1' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-terra-incognita-mountain-100' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-terra-incognita-mountain-50' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-terra-incognita-rango-55' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-terra-incognita-rango-75' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-neve-tornado-50-S' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-neve-sherpa-100' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-neve-galaxy-95' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-neve-galaxy-75' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-neve-galaxy-60' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'rukzak-travel-extreme-denali-55' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'ryukzak-turisticheskiy-osprey-kestrel-38' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palatka-ultralegkaya-terra-incognita-ligera-2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palatka-tramp-nishe-3-v2' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palatka-tramp-cloud-2-si' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palatka-tramp-air-1-si' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'tent-travel-extreme-aura' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'Tent-SOL-Green' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palatka-tent-odnosloynaya-sol-fisher' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'trekkingovye-palki-tramp-Scout-140' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'trekkingovye-palki-tramp-Trail-140' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'trekingovye-palki-tramp-zero-gravity-carbon-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'trekkingovye-palki-tramp-Guide-135' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'trekkingovye-palki-tramp-Route-34' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'nakonechnik-dlya-trekkingovykh-palok-tramp-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'nasadka-kolpachok-dlya-trekkingovykh-palok-tramp-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kreleniya-fast-lock-16mm-dlya-trekkingovykh-palok-tramp-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'kreleniya-fast-lock-18mm-dlya-trekkingovykh-palok-tramp-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palki-dlya-skandinavskoy-khodby-tramp-compact-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palki-dlya-skandinavskoy-khodby-tramp-FITNESS-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'nasadka-kolpachok-dlya-palok-tramp-skandinavskaya-hodyba-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'nasadka-kolpachok-usilennaya-dlya-palok-tramp-skandinavskaya-hodyba-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'nasadka-kolpachok-s-shipami-dlya-palok-tramp-skandinavskaya-hodyba-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'temlyak-dlya-palok-tramp-fitness-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'temlyak-dlya-palok-tramp-Flash-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'palki-dlya-skandinavskoy-khodby-tramp-Flash-para' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-kokon-terra-incognita-Pharaon-Evo-200' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-kokon-terra-incognita-pharaon-evo-300' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-200' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-300' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-200-wide' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-300-wide' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-400-Wide' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-200-JR' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-asleep-300-JR' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
        'spalnik-odeyalo-s-kapyushonom-terra-incognita-campo-300' => 'prokat-turisticheskogo-snaryazheniya-Kiev',
    ];
    // END LIST

    /** @var array<string, string>|null key => category slug */
    private static ?array $byKey = null;

    /** The category slug a hidden product's retired address leads to, or null when the slug is not on the list. */
    public static function targetFor(string $slug): ?string
    {
        $key = LegacyAddressKey::of($slug);

        return $key === '' ? null : (self::index()[$key] ?? null);
    }

    /** @return array<string, string> legacy slug => category slug */
    public static function all(): array
    {
        return self::LIST;
    }

    /** @return array<string, string> key => category slug */
    private static function index(): array
    {
        if (self::$byKey === null) {
            self::$byKey = [];
            foreach (self::LIST as $slug => $target) {
                self::$byKey[LegacyAddressKey::of((string) $slug)] = $target;
            }
        }

        return self::$byKey;
    }
}
