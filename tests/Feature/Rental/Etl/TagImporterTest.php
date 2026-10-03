<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\TagImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\CatalogueTagTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyTagSource;
use Tests\TestCase;

/**
 * docs/tasks/P-92-product-tags-keywords.md. Transformation rules against
 * fixtures; no connection to the real legacy database.
 */
class TagImporterTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $legacyId): CatalogueProduct
    {
        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => "product-{$legacyId}", 'is_rentable' => true,
            'max_quantity' => 1, 'servicing_days' => 0, 'deposit_amount' => 1500, 'legacy_id' => $legacyId,
        ]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => "Товар {$legacyId}", 'description' => 'Опис']);
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1234.5, 'is_available' => true, 'sort' => 0, 'legacy_id' => $legacyId * 10,
        ]);

        return $product;
    }

    /**
     * Products 100 and 101 carry tags, 102 carries none. Tags 1 and 2 differ
     * only by case and 3 only by a diacritic: all three must stay separate.
     * Only tag 1 has a Ukrainian name.
     */
    private function fixture(): FakeLegacyTagSource
    {
        $this->product(100);
        $this->product(101);
        $this->product(102);

        return (new FakeLegacyTagSource)
            ->addTag(1, 'палатки Tramp')->addTag(2, 'Палатки TRAMP')->addTag(3, 'Ñandu')->addTag(4, 'Nandu')
            ->addLink(100, 1)->addLink(100, 2)->addLink(101, 2)->addLink(101, 3)->addLink(101, 4)
            ->addUk(1, 'намети Tramp')
            // A uk name for a tag legacy does not have in scope: nowhere to attach it.
            ->addUk(99, 'тег без тега');
    }

    private function summaryOf(): array
    {
        return [
            'tags' => CatalogueTag::count(),
            'translations' => CatalogueTagTranslation::count(),
            'links' => DB::table('catalogue_product_tag')->count(),
        ];
    }

    public function test_tags_come_across_as_they_are_with_legacy_id(): void
    {
        $summary = (new TagImporter($this->fixture()))->import();

        $this->assertSame(4, $summary->tags);
        $this->assertSame(4, $summary->translationsRu);
        $this->assertSame(1, $summary->translationsUk);
        $this->assertSame(5, $summary->productLinks);
        $this->assertSame(['tags' => 4, 'translations' => 5, 'links' => 5], $this->summaryOf());

        $this->assertSame([1, 2, 3, 4], CatalogueTag::orderBy('legacy_id')->pluck('legacy_id')->map(fn ($v) => (int) $v)->all());
        $this->assertTrue(CatalogueTag::where('legacy_id', 1)->first()->translations()->where('locale', 'ru')->where('name', 'палатки Tramp')->exists());
    }

    public function test_nothing_is_cleaned_or_merged(): void
    {
        (new TagImporter($this->fixture()))->import();

        // Case and diacritic variants stay four distinct rows, bytes intact.
        $names = CatalogueTagTranslation::where('locale', 'ru')->orderBy('catalogue_tag_id')->pluck('name')->all();
        $this->assertSame(['палатки Tramp', 'Палатки TRAMP', 'Ñandu', 'Nandu'], $names);
    }

    public function test_a_missing_ukrainian_name_creates_no_row_and_an_orphan_name_is_not_imported(): void
    {
        (new TagImporter($this->fixture()))->import();

        $this->assertSame(1, CatalogueTagTranslation::where('locale', 'uk')->count());
        $this->assertSame(0, CatalogueTagTranslation::whereRaw("TRIM(name) = ''")->count());
        $this->assertFalse(CatalogueTagTranslation::where('name', 'тег без тега')->exists());
        $this->assertSame('намети Tramp', CatalogueTag::where('legacy_id', 1)->first()->translations()->where('locale', 'uk')->value('name'));
    }

    public function test_a_product_without_tags_stays_without_them(): void
    {
        (new TagImporter($this->fixture()))->import();

        $this->assertSame(0, CatalogueProduct::where('legacy_id', 102)->first()->tags()->count());
        $this->assertSame(2, CatalogueProduct::where('legacy_id', 100)->first()->tags()->count());
        $this->assertSame(3, CatalogueProduct::where('legacy_id', 101)->first()->tags()->count());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $source = $this->fixture();
        (new TagImporter($source))->import();

        $before = $this->summaryOf();
        $ids = CatalogueTag::orderBy('id')->pluck('id')->all();
        $stamp = DB::table('catalogue_tag_translations')->orderBy('id')->get()->map(fn ($r) => [$r->id, $r->name, $r->locale])->all();

        (new TagImporter($source))->import();

        $this->assertSame($before, $this->summaryOf());
        $this->assertSame($ids, CatalogueTag::orderBy('id')->pluck('id')->all());
        $this->assertSame($stamp, DB::table('catalogue_tag_translations')->orderBy('id')->get()->map(fn ($r) => [$r->id, $r->name, $r->locale])->all());
    }

    public function test_a_link_or_tag_gone_from_legacy_is_pruned_on_the_next_run(): void
    {
        $source = $this->fixture();
        (new TagImporter($source))->import();

        $source->removeLink(100, 1);
        $summary = (new TagImporter($source))->import();

        $this->assertSame(1, $summary->linksPruned);
        $this->assertSame(4, DB::table('catalogue_product_tag')->count());
        // Tag 1 is still carried: the fixture's tags() did not change.
        $this->assertSame(4, CatalogueTag::count());
    }

    public function test_hand_made_tags_are_left_alone(): void
    {
        $source = $this->fixture();
        $mine = CatalogueTag::create(['legacy_id' => null]);
        CatalogueProduct::where('legacy_id', 100)->first()->tags()->attach($mine->id);

        (new TagImporter($source))->import();

        $this->assertTrue(CatalogueTag::whereKey($mine->id)->exists());
        $this->assertTrue(CatalogueProduct::where('legacy_id', 100)->first()->tags()->whereKey($mine->id)->exists());
    }

    public function test_product_names_descriptions_and_prices_do_not_change(): void
    {
        $source = $this->fixture();
        $snapshot = fn () => [
            DB::table('catalogue_product_translations')->orderBy('id')->get()->map(fn ($r) => [$r->locale, $r->name, $r->summary, $r->description, $r->extra_info])->all(),
            (string) DB::table('catalogue_product_variants')->sum('price'),
            (string) DB::table('catalogue_products')->sum('deposit_amount'),
            DB::table('catalogue_products')->count(),
        ];
        $before = $snapshot();

        (new TagImporter($source))->import();
        (new TagImporter($source))->import();

        $this->assertSame($before, $snapshot());
    }

    public function test_a_link_to_a_product_that_was_not_imported_is_counted_not_invented(): void
    {
        $source = $this->fixture()->addLink(555, 1);

        $summary = (new TagImporter($source))->import();

        $this->assertSame(1, $summary->linksSkippedNoProduct);
        $this->assertSame(5, DB::table('catalogue_product_tag')->count());
        $this->assertSame(3, CatalogueProduct::count());
    }
}
