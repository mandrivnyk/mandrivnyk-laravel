<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-311: the six categories legacy publishes with no products, twelve addresses in two languages.
 * `remont-…` is served as a page (a row made by `rental:catalogue:repair-category:seed`, `legacy_id` NULL so the importer
 * neither rewrites nor prunes it); the five "bu" ones answer 301 to the rental root in the same
 * language and have no rows. Every request goes through HTTP.
 */
class SixEmptyCategoriesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const REMONT = 'remont-turisticheskogo-snaryazheniya';

    private const ROOT = 'prokat-turisticheskogo-snaryazheniya-Kiev';

    private const BU = ['palatka-bu-Kiev', 'ryukzaki-bu-Kiev', 'spalniki-bu-Kiev', 'snegostupy-bu-Kiev', 'lyzhi-bu-Kiev'];

    /** Legacy bytes, measured 2026-10-17; the sha1 is of the text exactly as legacy holds it. */
    private const TEXT = [
        'ru' => ['name' => [33, '45ca812b51b8b0a0859018b5851d2b1f34e4b1ee'], 'description' => [1669, '9bb7e07933f3ee9750d7ccd4eb2d3aa5bd67fa32'], 'seo_description' => [127, 'bc7a36a4abfc6d18ae3fdcc496e2c83d40625b77']],
        'uk' => ['name' => [35, '7df96beb1871e1c0883bd46d96af19e44cad3caa'], 'description' => [1645, 'fac3a2e59ed6b76be97b09d28203caa873e2418b'], 'seo_title' => [87, 'e1cd9a07979710a0c732c28c9b17218d1744bf84'], 'seo_description' => [238, '069306f042dc8bc1d6a15f373f68be6a807cdfaf']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('rental:catalogue:repair-category:seed')->assertSuccessful();
        $this->assertSame(0, CatalogueCategory::where('slug', self::REMONT)->count(), 'plan only: writes nothing');
        $this->artisan('rental:catalogue:repair-category:seed', ['--apply' => true])->assertSuccessful();
    }

    private function remont(): CatalogueCategory
    {
        return CatalogueCategory::where('slug', self::REMONT)->firstOrFail();
    }

    /** @return array<string, mixed> everything that identifies the row and its text */
    private function footprint(): array
    {
        $category = $this->remont();

        return [
            $category->only(['id', 'parent_id', 'legacy_id', 'slug', 'is_active']),
            $category->translations()->orderBy('locale')->get(['locale', 'name', 'description', 'seo_title', 'seo_description'])->toArray(),
        ];
    }

    public function test_the_command_carries_legacys_text_byte_for_byte_in_both_languages(): void
    {
        $category = $this->remont();
        $this->assertNull($category->legacy_id);
        $this->assertNull($category->parent_id);
        $this->assertTrue($category->is_active);

        foreach (self::TEXT as $locale => $fields) {
            $translation = $category->translations->firstWhere('locale', $locale);
            foreach ($fields as $field => [$bytes, $sha1]) {
                $this->assertSame($bytes, strlen((string) $translation->{$field}), "{$locale}.{$field} length");
                $this->assertSame($sha1, sha1((string) $translation->{$field}), "{$locale}.{$field} bytes");
            }
        }
        $this->assertNull($category->translations->firstWhere('locale', 'ru')->seo_title, 'blank in legacy -> NULL');
    }

    public function test_a_second_apply_touches_nothing_and_a_hand_edited_row_is_left_alone(): void
    {
        $this->remont()->translations()->where('locale', 'uk')->update(['name' => 'Інша назва']);
        $before = $this->footprint();

        $this->artisan('rental:catalogue:repair-category:seed', ['--apply' => true])->assertSuccessful();

        $this->assertSame($before, $this->footprint());
        $this->assertSame(1, CatalogueCategory::where('slug', self::REMONT)->count());
    }

    public function test_remont_is_a_page_with_its_text_in_each_language_at_its_category_address(): void
    {
        $uk = $this->get($this->at('/category/'.self::REMONT.'/'))->assertOk()->getContent();
        $ru = $this->get($this->at('/ru/category/'.self::REMONT.'/'))->assertOk()->getContent();

        $this->assertStringContainsString('Ремонт спорядження', $uk);
        $this->assertStringContainsString('Ремонт снаряжения', $ru);
        $this->assertStringContainsString('від 100 грн', $uk);
        $this->assertStringContainsString('от 100 грн/колено', $ru);
        $this->assertStringNotContainsString('от 100 грн/колено', $uk, 'no description in the wrong language');
    }

    public function test_the_five_bu_categories_answer_301_to_the_root_in_the_language_asked_and_the_root_answers_200(): void
    {
        $this->category(self::ROOT);

        foreach (self::BU as $slug) {
            $this->get($this->at('/category/'.$slug.'/'))->assertStatus(301)->assertRedirect($this->at('/category/'.self::ROOT.'/'));
            $this->get($this->at('/ru/category/'.$slug.'/'))->assertStatus(301)->assertRedirect($this->at('/ru/category/'.self::ROOT.'/'));
        }
        $this->get($this->at('/category/'.self::ROOT.'/'))->assertOk();
        $this->get($this->at('/ru/category/'.self::ROOT.'/'))->assertOk();
    }

    public function test_no_bu_category_is_a_row_so_no_live_address_is_added(): void
    {
        $this->assertSame(0, CatalogueCategory::whereIn('slug', self::BU)->count());
        $this->assertSame(0, CatalogueCategory::where('slug', 'turisticheskoe-snaryazheniya-bu-Kiev')->count());
    }

    public function test_a_bu_redirect_needs_a_live_root_other_spellings_are_404_and_the_list_is_not_a_prefix_rule(): void
    {
        $this->get($this->at('/category/'.self::BU[0].'/'))->assertNotFound();

        $this->category(self::ROOT);
        $this->get($this->at('/category/palatka-bu-kiev/'))->assertNotFound();
        $this->get($this->at('/category/palatka-bu-Kiev-2/'))->assertNotFound();
        $this->get($this->at('/category/turisticheskoe-snaryazheniya-bu-Kiev/'))->assertNotFound();
    }

    public function test_a_second_import_run_and_the_prune_leave_the_row_and_its_text_as_they_were(): void
    {
        $before = $this->footprint();
        $source = fn () => (new FakeLegacyCatalogueSource)->addCategory(1, 0, 'Палатки', true, 'Намети');
        $categories = fn () => CatalogueCategory::query()->orderBy('id')->get(['id', 'parent_id', 'legacy_id', 'slug', 'is_active'])->toArray();

        (new CatalogueImporter($source()))->import();
        $afterFirst = $categories();
        (new CatalogueImporter($source()))->import();

        $this->assertSame($before, $this->footprint());
        $this->assertSame($afterFirst, $categories(), 'second run changes nothing');
        $this->assertNotNull(CatalogueCategory::where('legacy_id', 1)->first());

        $this->artisan('rental:catalogue:prune-non-rental')->assertSuccessful();
        $this->assertSame($before, $this->footprint());
        $this->assertSame(2, CatalogueCategory::count());
        $this->assertSame(2, DB::table('catalogue_category_translations')->where('catalogue_category_id', $this->remont()->id)->count());
    }

    public function test_all_twelve_addresses_have_a_named_answer(): void
    {
        $this->category(self::ROOT);
        $answers = [];
        foreach (['', '/ru'] as $prefix) {
            foreach ([self::REMONT, ...self::BU] as $slug) {
                $answers[$prefix.'/category/'.$slug.'/'] = $this->get($this->at($prefix.'/category/'.$slug.'/'))->getStatusCode();
            }
        }

        $this->assertSame([
            '/category/'.self::REMONT.'/' => 200,
            '/category/palatka-bu-Kiev/' => 301, '/category/ryukzaki-bu-Kiev/' => 301, '/category/spalniki-bu-Kiev/' => 301,
            '/category/snegostupy-bu-Kiev/' => 301, '/category/lyzhi-bu-Kiev/' => 301,
            '/ru/category/'.self::REMONT.'/' => 200,
            '/ru/category/palatka-bu-Kiev/' => 301, '/ru/category/ryukzaki-bu-Kiev/' => 301, '/ru/category/spalniki-bu-Kiev/' => 301,
            '/ru/category/snegostupy-bu-Kiev/' => 301, '/ru/category/lyzhi-bu-Kiev/' => 301,
        ], $answers);
    }
}
