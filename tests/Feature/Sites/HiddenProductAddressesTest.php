<?php

namespace Tests\Feature\Sites;

use App\Models\User;
use App\Modules\Rental\Etl\LegacyAddressKey;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Sites\Support\RetiredHiddenProductAddresses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-357: the 294 hidden legacy products that we do not import still have indexed addresses, and
 * production answers each with one 301 (`redirectHiddenProduct()`, `shopProkat.plugin.php` lines
 * 881-893). The list is frozen and collected from the legacy data; here it is held against an
 * ORACLE THAT IS NOT THE LIST - the production snapshot - so a target that is not a category
 * page of the old site turns this red. And the lookup key is legacy's `normalizeSlug()`.
 */
class HiddenProductAddressesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    private const ROOT = 'prokat-turisticheskogo-snaryazheniya-Kiev';

    private const OLD_415 = 'kotelok-Fire Maple FMC-212-M-na-2-8-L';

    private const NEW_415 = 'kotelok-fire-maple-fmc-212-m-na-2-8-l';

    private const NEW_458 = 'kotelok-fire-maple-fmc-x202-1-7l';

    /** @return list<string> the category pages of the old site that answered 200 */
    private function snapshotCategories(): array
    {
        $snapshot = Snapshot::fromJson((string) file_get_contents(base_path(self::SNAPSHOT)));
        $slugs = [];
        foreach ($snapshot->pages as $page) {
            if ($page->status === 200 && preg_match('~^https://[^/]+/category/([^/]+)/$~', $page->url, $m)) {
                $slugs[] = rawurldecode($m[1]);
            }
        }

        return $slugs;
    }

    private function allCategories(): void
    {
        foreach ($this->snapshotCategories() as $slug) {
            $this->category($slug);
        }
    }

    public function test_the_list_is_294_named_addresses_and_every_target_is_a_category_page_of_the_old_site(): void
    {
        $list = RetiredHiddenProductAddresses::all();
        $this->assertCount(294, $list);
        $this->assertSame('2026-10-18', RetiredHiddenProductAddresses::COLLECTED);

        $pages = array_flip($this->snapshotCategories());
        $this->assertCount(55, $pages, 'the snapshot has 55 category pages');
        $broken = array_filter($list, fn (string $target) => ! isset($pages[$target]));
        $this->assertSame([], $broken, 'targets that are not a category page of the old site');
        $this->assertArrayHasKey(self::ROOT, $pages);
    }

    public function test_the_key_of_the_list_is_unambiguous_and_never_empty(): void
    {
        $byKey = [];
        foreach (RetiredHiddenProductAddresses::all() as $slug => $target) {
            $key = LegacyAddressKey::of((string) $slug);
            $this->assertNotSame('', $key, $slug);
            $this->assertSame($byKey[$key] ?? $target, $target, "two targets for the key of {$slug}");
            $byKey[$key] = $target;
        }
        // 293 keys for 294 slugs: `Termonoski-Lasting-SCK` and `termonoski-lasting-sck` are two legacy products with one key and one target.
        $this->assertCount(293, $byKey);
    }

    public function test_every_one_of_the_294_addresses_answers_one_301_to_a_page_that_answers_200_in_both_languages(): void
    {
        $this->allCategories();
        $answered = 0;

        foreach (RetiredHiddenProductAddresses::all() as $slug => $target) {
            foreach (['' => 'uk', '/ru' => 'ru'] as $prefix => $lang) {
                $this->get($this->at($prefix.'/product/'.rawurlencode((string) $slug).'/'))
                    ->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.$target.'/'));
                $this->get($this->at($prefix.'/category/'.$target.'/'))->assertOk()->assertSee('<html lang="'.$lang.'"', false);
                $answered++;
            }
        }

        $this->assertSame(588, $answered);
    }

    public function test_a_category_of_ours_that_is_not_there_gives_no_redirect_as_in_legacy(): void
    {
        $this->category('some-other');

        $this->get($this->at('/product/baff-neck-tube-1904092/'))->assertNotFound();
    }

    public function test_the_key_finds_the_list_in_every_spelling_and_the_address_is_never_rewritten(): void
    {
        $this->allCategories();
        $to = $this->at('/category/'.self::ROOT.'/');

        foreach ([
            'termonoski-lasting-CXS',
            'TERMONOSKI-LASTING-CXS',
            'termonoski+lasting+cxs',
            'termonoski%20lasting%20cxs',
            "termonoski-lasting-cxs\n",
            "termonoski-lasting\ncxs",
            "termonoski-lasting-C\u{0425}S",   // the Cyrillic "Х" for the Latin "X"
            "termonoski-lasting-c\u{0445}s",
        ] as $spelling) {
            $this->get($this->at('/product/'.rawurlencode($spelling).'/'))->assertStatus(301)->assertRedirect($to);
        }
        // The same through a literal `+` and a literal `%20` in the path, as the old links write them.
        $this->get($this->at('/product/termonoski+lasting+cxs/'))->assertStatus(301)->assertRedirect($to);
        $this->get($this->at('/product/termonoski%20lasting%20cxs/'))->assertStatus(301)->assertRedirect($to);
        $this->get($this->at('/product/termonoski-lasting-cxs%0A/'))->assertStatus(301)->assertRedirect($to);

        // Not a spelling of anything on the list.
        $this->get($this->at('/product/termonoski-lasting-cxz/'))->assertNotFound();
        $this->get($this->at('/product/termonoski/'))->assertNotFound();
        $this->get($this->at('/product/---/'))->assertNotFound();
    }

    public function test_the_two_pots_are_found_in_the_spellings_of_legacys_comment_and_all_lead_to_the_same_target(): void
    {
        $this->product(self::NEW_415);
        $this->product(self::NEW_458);
        $to415 = $this->at('/product/'.self::NEW_415.'/');
        $to458 = $this->at('/product/'.self::NEW_458.'/');

        foreach ([
            rawurlencode(self::OLD_415),                      // %20
            str_replace('%20', '+', rawurlencode(self::OLD_415)),   // +
            rawurlencode("kotelok-Fire Maple FMC-212-M-na-2-8-L\n"), // a line break
            rawurlencode("kotelok-Fire Maple\nFMC-212-M-na-2-8-L"),
            rawurlencode('KOTELOK-FIRE MAPLE FMC-212-M-NA-2-8-L'),
        ] as $segment) {
            $this->get($this->at('/product/'.$segment.'/'))->assertStatus(301)->assertRedirect($to415);
            $this->get($this->at('/ru/product/'.$segment.'/'))->assertStatus(301)->assertRedirect($this->at('/ru/product/'.self::NEW_415.'/'));
        }

        foreach ([
            rawurlencode("kotelok-fire-maple--FMC-\u{0425}202-1-7L"),        // the retired form, Cyrillic "Х"
            rawurlencode('kotelok-fire-maple--FMC-X202-1-7L'),                // Latin "X"
            rawurlencode("kotelok-fire-maple--FMC-\u{0445}202-1-7L"),         // Cyrillic lower case
            str_replace('-', '+', rawurlencode("kotelok-fire-maple--FMC-\u{0425}202-1-7L")),
            rawurlencode("kotelok-fire-maple--FMC-\u{0425}202-1-7L\n"),
        ] as $segment) {
            $this->get($this->at('/product/'.$segment.'/'))->assertStatus(301)->assertRedirect($to458);
        }
    }

    public function test_a_published_product_is_never_taken_for_a_list_entry_and_the_list_is_only_asked_after_the_column(): void
    {
        $this->allCategories();
        $this->product('termonoski-lasting-cxs');
        $this->product('Baff-Neck-Tube-1904092', published: false);

        $this->get($this->at('/product/termonoski-lasting-cxs/'))->assertOk();
        // A published record is found by the column; its case variant is the 301 to the stored spelling, not to the list's category.
        $this->get($this->at('/product/TERMONOSKI-LASTING-CXS/'))->assertStatus(301)->assertRedirect($this->at('/product/termonoski-lasting-cxs/'));
        // A hidden product of ours wins over the list, and goes to the root because it has no category.
        $this->get($this->at('/product/baff-neck-tube-1904092/'))->assertStatus(301)->assertRedirect($this->at('/category/'.self::ROOT.'/'));
    }

    public function test_the_backend_exception_of_legacy_is_not_carried_over_the_address_redirects_for_everyone(): void
    {
        $this->allCategories();
        $user = User::factory()->create();

        $this->actingAs($user)->get($this->at('/product/baff-neck-tube-1904092/'))->assertStatus(301);
        $this->actingAs($user)->get($this->at('/product/baff-neck-tube-1904092/'), ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(301);
    }

    public function test_the_catalogue_root_not_active_gives_no_address(): void
    {
        $this->allCategories();
        CatalogueCategory::where('slug', self::ROOT)->update(['is_active' => false]);

        $this->get($this->at('/product/baff-neck-tube-1904092/'))->assertNotFound();
    }

    public function test_the_frozen_set_is_294_slugs_with_one_target_written_by_the_rule_not_294_times(): void
    {
        $all = RetiredHiddenProductAddresses::all();

        $this->assertCount(294, $all);
        $this->assertSame([self::ROOT], array_values(array_unique($all)), 'one target for the whole set');
        $this->assertSame(self::ROOT, config('sites.prokat.retired_categories_target'));
        // The target is not in the frozen block: the block holds no category at all today.
        $source = (string) file_get_contents(app_path('Modules/Sites/Support/RetiredHiddenProductAddresses.php'));
        $this->assertSame(0, substr_count($source, "' => 'prokat-"), 'the root is the rule, not a column');
        $this->assertMatchesRegularExpression('~private const OWN_CATEGORY = \[\s*\];~', $source);
    }

    public function test_a_hidden_product_with_an_active_category_goes_to_its_own_and_the_rest_to_the_root(): void
    {
        $this->category(self::ROOT);
        $this->category('its-own-category');
        $this->category('own-but-not-active', active: false);
        RetiredHiddenProductAddresses::fake(
            ['with-category-1', 'with-category-2', 'with-inactive-own', 'no-category'],
            ['with-category-1' => 'its-own-category', 'with-category-2' => 'its-own-category', 'with-inactive-own' => 'own-but-not-active'],
        );

        try {
            $this->assertSame('its-own-category', RetiredHiddenProductAddresses::targetFor('with-category-1'));
            $this->assertSame(self::ROOT, RetiredHiddenProductAddresses::targetFor('no-category'));
            $this->assertNull(RetiredHiddenProductAddresses::targetFor('not-on-the-list'));

            foreach (['' => 'its-own-category', '/ru' => 'its-own-category'] as $prefix => $own) {
                $this->get($this->at($prefix.'/product/with-category-1/'))->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.$own.'/'));
                $this->get($this->at($prefix.'/product/WITH+Category-2/'))->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.$own.'/'));
                $this->get($this->at($prefix.'/product/no-category/'))->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.self::ROOT.'/'));
                // A category that is not active here gives no address of its own, as in legacy: the root.
                $this->get($this->at($prefix.'/product/with-inactive-own/'))->assertStatus(301)->assertRedirect($this->at($prefix.'/category/'.self::ROOT.'/'));
            }
            $this->get($this->at('/product/not-on-the-list/'))->assertNotFound();
        } finally {
            RetiredHiddenProductAddresses::fake(null);
        }
    }
}
