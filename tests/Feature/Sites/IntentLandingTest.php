<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueVariantStock;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Seo\Baseline\HtmlPageParser;
use App\Modules\Seo\Baseline\Snapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesIntentLandingKits;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-321: the three intent landings in two languages (six addresses). The expected texts are the
 * production snapshot's, character for character; the expected prices are computed here from the
 * fixture's tariffs, never read from the page.
 */
class IntentLandingTest extends TestCase
{
    use CreatesIntentLandingKits;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    private const ROOT = 'https://prokat.mandrivnyk.kiev.ua';

    /** kind => [Ukrainian path, Russian path] */
    private const PAGES = [
        'hike' => ['/prokat-sporyadzhennya-dlya-pokhodu/', '/ru/prokat-snaryazheniya-dlya-pokhoda/'],
        'terms' => ['/prokat-na-vykhidni/', '/ru/prokat-na-vykhodnye/'],
        'groups' => ['/prokat-sporyadzhennya-dlya-grup/', '/ru/prokat-snaryazheniya-dlya-grupp/'],
    ];

    /** The kits as the theme gives them: legacy_id => quantity (the owner's decision, copied as is). */
    private const KITS = [
        'hike' => [
            [306 => 1, 476 => 1, 388 => 1, 474 => 1, 394 => 1],
            [356 => 1, 476 => 2, 388 => 2, 474 => 2, 394 => 1, 458 => 1],
            [490 => 1, 476 => 4, 388 => 4, 474 => 4, 393 => 1, 408 => 1],
        ],
        'groups' => [
            [490 => 2, 356 => 1, 476 => 10, 388 => 10, 393 => 2, 408 => 1],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->kitProducts();
    }

    /** @return list<array{0: string, 1: string}> kind, path */
    public static function addresses(): array
    {
        $rows = [];
        foreach (self::PAGES as $kind => $paths) {
            foreach ($paths as $path) {
                $rows[] = [$kind, $path];
            }
        }

        return $rows;
    }

    private function snapshotPage(string $path): object
    {
        $snapshot = Snapshot::fromJson((string) file_get_contents(base_path(self::SNAPSHOT)));
        foreach ($snapshot->pages as $page) {
            if ($page->url === self::ROOT.$path) {
                return $page;
            }
        }
        $this->fail("{$path} is not in the snapshot");
    }

    private function body(string $path): string
    {
        return $this->get($this->at($path))->assertOk()->getContent();
    }

    /** @return array<int, array{totals: array<int, int>, deposit: int}> by kit position, as printed */
    private function printedKits(string $html): array
    {
        $kits = [];
        foreach (array_slice(explode('<article', $html), 1) as $card) {
            preg_match_all('~<strong>([\d ]+) грн</strong>~u', $card, $sums);
            preg_match('~(?:Застава|Залог) за комплект: ([\d ]+) грн~u', $card, $deposit);
            $kits[] = [
                'totals' => array_map(fn (string $sum) => (int) str_replace(' ', '', $sum), $sums[1]),
                'deposit' => (int) str_replace(' ', '', $deposit[1] ?? '0'),
            ];
        }

        return $kits;
    }

    /** @param array<int, int> $items @param list<int> $days @return list<int> */
    private function expectedTotals(array $items, array $days): array
    {
        return array_map(fn (int $day) => array_sum(array_map(fn (int $id, int $qty) => $this->kitTierPrice($id, $day) * $qty, array_keys($items), $items)), $days);
    }

    /** P-388: the phone of a landing is the settings row's; the messengers are not in the table and stay in the config. */
    public function test_the_phone_of_a_landing_is_the_one_in_the_shop_settings(): void
    {
        RentalShopSetting::fetch()->update(['phone' => 'тел. 050 111 22 33']);

        $html = html_entity_decode($this->body(self::PAGES['hike'][0]));

        $this->assertStringContainsString('<a href="tel:+380501112233">050-111-22-33</a>', $html);
        $this->assertStringContainsString('050-111-22-33', $html);
        $this->assertStringNotContainsString('936624936', $html);
        $this->assertStringContainsString('viber://chat?number='.config('sites.contacts.viber'), $html);
    }

    #[DataProvider('addresses')]
    public function test_every_address_answers_200_is_self_canonical_and_pairs_with_the_other_language(string $kind, string $path): void
    {
        $html = $this->body($path);
        $page = (new HtmlPageParser)->parse($html);
        $set = array_map(fn (string $href) => str_replace('http://prokat.mandrivnyk.test', self::ROOT, $href), $page['hreflang']);
        ksort($set);

        $this->assertSame(self::ROOT.$path, str_replace('http://prokat.mandrivnyk.test', self::ROOT, (string) $page['canonical']));
        $this->assertSame(['ru', 'uk', 'x-default'], array_keys($set));
        $this->assertSame(self::ROOT.self::PAGES[$kind][0], $set['uk']);
        $this->assertSame(self::ROOT.self::PAGES[$kind][1], $set['ru']);
        $this->assertSame($set['uk'], $set['x-default'], 'x-default is the Ukrainian address');
        $this->assertStringContainsString('<html lang="'.($path === self::PAGES[$kind][0] ? 'uk' : 'ru').'">', $html);
        $this->assertFalse($page['noindex']);
        // The language switch leads to the same kind in the other language.
        $other = $path === self::PAGES[$kind][0] ? self::PAGES[$kind][1] : self::PAGES[$kind][0];
        $this->assertStringContainsString('href="http://prokat.mandrivnyk.test'.$other.'"', $html);
    }

    public function test_an_address_without_its_slash_goes_to_the_one_with_it(): void
    {
        $this->get('http://'.config('sites.prokat.host').'/prokat-na-vykhidni')->assertStatus(301)->assertRedirect('http://'.config('sites.prokat.host').'/prokat-na-vykhidni/');
    }

    #[DataProvider('addresses')]
    public function test_h1_title_and_description_are_the_snapshots_character_for_character_and_h1_is_not_the_title(string $kind, string $path): void
    {
        $html = $this->body($path);
        $page = (new HtmlPageParser)->parse($html);
        $expected = $this->snapshotPage($path);

        $this->assertSame($expected->h1, $page['h1']);
        $this->assertSame($expected->title, $page['title']);
        $this->assertSame($expected->metaDescription, $page['meta_description']);
        $this->assertNotSame($page['h1'], $page['title']);
        $this->assertGreaterThanOrEqual(100, mb_strlen($page['meta_description']));
        $this->assertLessThanOrEqual(160, mb_strlen($page['meta_description']));
        $this->assertSame(1, substr_count($html, '<h1'), 'one h1');
    }

    #[DataProvider('addresses')]
    public function test_the_structured_data_has_exactly_the_eight_types_of_the_snapshot_and_no_others(string $kind, string $path): void
    {
        $html = $this->body($path);
        $expected = ['City', 'ContactPoint', 'Country', 'LocalBusiness', 'OfferCatalog', 'Organization', 'PostalAddress', 'Store'];

        $this->assertSame($expected, $this->snapshotPage($path)->jsonLdTypes, 'the snapshot has these eight');
        $this->assertSame($expected, (new HtmlPageParser)->parse($html)['json_ld_types']);

        $this->assertSame(1, preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $blocks), 'one block');
        $found = [];
        $collect = function ($node) use (&$collect, &$found) {
            if (is_array($node)) {
                foreach ($node as $key => $value) {
                    if ($key === '@type') {
                        array_push($found, ...(array) $value);
                    } else {
                        $collect($value);
                    }
                }
            }
        };
        $collect(json_decode($blocks[1][0], true));
        $found = array_values(array_unique($found));
        sort($found);
        $this->assertSame($expected, $found);
        foreach (['WebPage', 'BreadcrumbList', 'Product', 'ItemList', 'AggregateOffer', 'Offer', 'Review', 'FAQPage'] as $absent) {
            $this->assertNotContains($absent, $found);
        }
    }

    #[DataProvider('addresses')]
    public function test_the_prices_of_the_kits_are_the_sums_of_the_tariffs_and_the_deposit_is_the_used_price(string $kind, string $path): void
    {
        if ($kind === 'terms') {
            $this->assertStringContainsString('<table', $this->body($path), 'the terms page has a table, not kits');

            return;
        }

        $printed = $this->printedKits($this->body($path));
        $this->assertCount(count(self::KITS[$kind]), $printed);

        foreach (self::KITS[$kind] as $index => $items) {
            // Four terms: the weekend (2), 3, 5 and 7 days - and not one more.
            $this->assertSame($this->expectedTotals($items, [2, 3, 5, 7]), $printed[$index]['totals'], "{$path} kit {$index}");
            $this->assertSame(array_sum(array_map(fn (int $id, int $qty) => $this->kitDeposit($id) * $qty, array_keys($items), $items)), $printed[$index]['deposit']);
        }
    }

    #[DataProvider('addresses')]
    public function test_the_terms_table_prints_the_tariff_of_every_model_for_the_terms_up_to_fourteen_days(string $kind, string $path): void
    {
        if ($kind !== 'terms') {
            $this->assertStringNotContainsString('<table', $this->body($path), 'only the terms page has the table');

            return;
        }

        $html = $this->body($path);
        preg_match('~<table.*?</table>~s', $html, $table);
        $this->assertSame(8, substr_count($table[0], '<th scope="col">'), 'the model and seven columns: 1, weekend, 3, 5, 7, 14 days and the day at 7');

        preg_match_all('~<tr>\s*<th scope="row"><a href="([^"]*)">([^<]*)</a></th>(.*?)</tr>~s', $table[0], $rows, PREG_SET_ORDER);
        $order = [356, 478, 490, 476, 388, 474, 299, 394];
        $this->assertCount(8, $rows, 'eight models, in the theme order');

        foreach ($order as $position => $legacyId) {
            preg_match_all('~<td>(\d+)</td>~', $rows[$position][3], $cells);
            $expected = array_map(fn (int $day) => $this->kitTierPrice($legacyId, $day), [1, 2, 3, 5, 7, 14]);
            $expected[] = (int) round($this->kitTierPrice($legacyId, 7) / 7);
            $this->assertSame($expected, array_map('intval', $cells[1]), "model {$legacyId}");
            $this->assertStringContainsString("/product/kit-{$legacyId}/", $rows[$position][1]);
        }

        // The example sentence is about model 356: weekend, three days, a week, and a day at a week.
        [$weekend, $three, $week, $day] = [$this->kitTierPrice(356, 2), $this->kitTierPrice(356, 3), $this->kitTierPrice(356, 7), (int) round($this->kitTierPrice(356, 7) / 7)];
        $this->assertStringContainsString(
            $path === self::PAGES['terms'][0]
                ? " коштують {$weekend} грн замість {$three} грн, а тиждень — {$week} грн, тобто близько {$day} грн за добу."
                : " стоят {$weekend} грн вместо {$three} грн, а неделя — {$week} грн, то есть около {$day} грн в сутки.",
            $html,
        );
    }

    public function test_the_russian_pages_name_the_models_in_russian(): void
    {
        $this->assertStringContainsString('>Кит 306</a>', $this->body(self::PAGES['hike'][1]));
        $this->assertStringContainsString('>Кіт 306</a>', $this->body(self::PAGES['hike'][0]));
        $this->assertStringContainsString('href="/ru/product/kit-306/"', $this->body(self::PAGES['hike'][1]));
    }

    public function test_the_template_and_the_texts_hold_no_hard_coded_amount(): void
    {
        // Legacy's own test: the template may not match `\d{3,}\s*грн`. Ours is held to it in every
        // file that can print a landing - the view, both lang files, the controller, the pricer.
        $files = Finder::create()->files()->in([resource_path('views/sites/prokat'), lang_path()])->name(['landing.blade.php', 'landings.php'])
            ->append([app_path('Modules/Sites/Http/Controllers/Prokat/IntentLandingController.php'), app_path('Modules/Sites/Catalogue/IntentLandingKits.php')]);

        $scanned = 0;
        foreach ($files as $file) {
            $scanned++;
            $this->assertDoesNotMatchRegularExpression('/\b\d{3,}\s*грн/u', $file->getContents(), "{$file->getPathname()} hard-codes an amount");
        }
        $this->assertSame(5, $scanned, 'the view, two lang files, the controller and the pricer');
    }

    public function test_a_kit_with_a_missing_item_is_not_priced_and_the_page_says_so_and_the_log_names_the_product(): void
    {
        Log::spy();
        CatalogueProduct::where('legacy_id', 490)->update(['is_published' => false]);

        $hike = $this->body(self::PAGES['hike'][0]);
        $cards = array_slice(explode('<article', $hike), 1);

        $this->assertCount(3, $cards, 'the kit is still on the page');
        $this->assertStringNotContainsString('seo-kit__unavailable', $cards[0]);
        $this->assertStringNotContainsString('seo-kit__unavailable', $cards[1]);
        $this->assertStringContainsString('role="alert"', $cards[2]);
        $this->assertStringContainsString('Склад цього комплекту зараз не вдається порахувати', $cards[2]);
        $this->assertStringNotContainsString('<strong>', $cards[2], 'no total is printed for a kit that is short of an item');
        $this->assertStringNotContainsString('Застава', $cards[2]);
        $this->assertStringContainsString('<strong>', $cards[0]);

        // The groups kit holds 490 too; the terms table holds it as a row.
        $this->assertStringContainsString('role="alert"', $this->body(self::PAGES['groups'][1]));
        $terms = $this->body(self::PAGES['terms'][0]);
        $this->assertStringContainsString('role="alert"', $terms);
        $this->assertSame(7, substr_count($terms, '<th scope="row">'), 'the other seven models are still there');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => str_contains($message, 'kit items are missing') && $context['legacy_ids'] === [490])->atLeast()->once();
    }

    public function test_an_unknown_product_deleted_outright_is_missing_the_same_way_and_never_a_zero_price(): void
    {
        Log::spy();
        CatalogueProduct::where('legacy_id', 299)->delete();

        $terms = $this->body(self::PAGES['terms'][1]);
        $this->assertStringContainsString('role="alert"', $terms);
        $this->assertSame(7, substr_count($terms, '<th scope="row">'));
        $this->assertStringNotContainsString('<td>0</td>', $terms);
        $this->assertStringNotContainsString('role="alert"', $this->body(self::PAGES['hike'][0]), '299 is in no hike kit');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['legacy_ids'] === [299])->atLeast()->once();
    }

    public function test_every_product_of_the_kits_is_found_by_its_legacy_id_and_a_full_database_says_nothing(): void
    {
        Log::spy();
        foreach (self::PAGES as [$uk, $ru]) {
            foreach ([$uk, $ru] as $path) {
                $this->assertStringNotContainsString('role="alert"', $this->body($path));
            }
        }
        Log::shouldNotHaveReceived('warning');

        $configured = [];
        foreach ((array) config('sites.landings.pages') as $page) {
            foreach ($page['kits'] as $items) {
                array_push($configured, ...array_keys($items));
            }
        }
        $configured = array_values(array_unique($configured));
        sort($configured);
        $this->assertSame(self::KIT_PRODUCTS, $configured, 'the twelve products the card names, no more and no fewer');
    }

    public function test_the_landings_are_in_no_navigation(): void
    {
        // P-619: the home page is the owner's SOLAR theme now and has no `nav aria-label="menu"` at all; the
        // landings stand on it ON PURPOSE, as its «ready-made sets», which is content and not navigation.
        $pages = ['/product/kit-306/', ...array_merge(...array_values(self::PAGES))];
        $slugs = [];
        foreach ((array) config('sites.landings.pages') as $page) {
            array_push($slugs, ...array_values($page['slug']));
        }
        $this->assertCount(6, $slugs);

        $occurrences = 0;
        foreach ($pages as $path) {
            // P-623/P-630: a page in the SOLAR theme has no `nav aria-label="menu"`; the first solar called
            // its navigation `.sn-nav` and v3 calls it `.navigation`. The claim is the same on all three -
            // the menu of a page holds no landing - so the block that IS its menu is the one read, and a
            // page with none of them would fail here rather than pass unseen.
            $body = $this->body($path);
            preg_match('~<nav aria-label="menu">.*?</nav>~s', $body, $menu);
            if ($menu === []) {
                preg_match('~<div class="navigation container">.*?</div>~s', $body, $menu);
            }
            if ($menu === []) {
                preg_match('~<nav class="sn-nav"[^>]*>.*?</nav>~s', $body, $menu);
            }
            $this->assertNotSame([], $menu, "{$path}: the page has a menu to read");
            foreach ($slugs as $slug) {
                $occurrences += substr_count($menu[0], $slug);
            }
        }
        $this->assertSame(0, $occurrences, 'the menu of every page holds no landing');
    }

    public function test_the_page_does_not_change_with_the_state_of_the_park(): void
    {
        $before = array_map(fn (string $path) => $this->body($path), array_merge(...array_values(self::PAGES)));

        // The sleeping bags (476) are the item a group asks ten of. Scarce, then plentiful, with a
        // stock row on top: none of it may move a character of any landing.
        $bag = CatalogueProduct::where('legacy_id', 476)->first();
        $depot = Location::create(['code' => 'kit-depot', 'name' => 'Kit depot', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $variant = $bag->variants()->first();
        foreach ([[3, 1], [4417, 7731]] as [$capacity, $stock]) {
            $bag->update(['fleet_capacity' => $capacity]);
            CatalogueVariantStock::updateOrCreate(['catalogue_product_variant_id' => $variant->id, 'location_id' => $depot->id], ['quantity' => $stock]);
            $after = array_map(fn (string $path) => $this->body($path), array_merge(...array_values(self::PAGES)));
            $this->assertSame($before, $after, "capacity {$capacity} and stock {$stock} changed a landing");
        }
    }
}
