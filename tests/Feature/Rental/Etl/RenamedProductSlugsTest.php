<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\RenamedProductSlugs;
use App\Modules\Rental\Etl\SnapshotSlugGuard;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Seo\Baseline\Snapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * P-310: the two slugs production renamed on 2026-09-22 survive the importer, the retired forms
 * answer 301, and every product address of the snapshot is a slug of ours (and the other way round).
 */
class RenamedProductSlugsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    private const OLD_415 = 'kotelok-Fire Maple FMC-212-M-na-2-8-L';

    private const NEW_415 = 'kotelok-fire-maple-fmc-212-m-na-2-8-l';

    private const OLD_458 = "kotelok-fire-maple--FMC-\u{0425}202-1-7L";

    private const NEW_458 = 'kotelok-fire-maple-fmc-x202-1-7l';

    private function snapshot(): Snapshot
    {
        return Snapshot::fromJson((string) file_get_contents(base_path(self::SNAPSHOT)));
    }

    /** @return list<string> */
    private function snapshotSlugs(): array
    {
        return (new SnapshotSlugGuard)->compare($this->snapshot())['snapshot'];
    }

    private function dump(string $url415, string $url458): FakeLegacyCatalogueSource
    {
        $source = (new FakeLegacyCatalogueSource)->addCategory(1, 0, 'Казанки', true, 'Казанки');
        foreach ([415 => $url415, 458 => $url458, 500 => 'tent-other'] as $id => $url) {
            $source->addProduct(
                productId: $id, prokatId: $id + 1000, categoryId: 1, url: $url, enabled: true,
                prokatName: "Name {$id}", productName: null, prokatDescription: null, productDescription: null,
                productSummary: null, prokatExtraInfo: null, depositPrice: 0.0, minimumRentalDaysOverride: 0,
                weekendMode: -1, maximumQuantity: 1, bufferDays: 1, prices: [1 => 100], priceNext: 0,
            );
        }

        return $source;
    }

    public function test_the_importer_stores_the_snapshot_form_on_every_run(): void
    {
        (new CatalogueImporter($this->dump(self::OLD_415, self::OLD_458)))->import();
        (new CatalogueImporter($this->dump(self::OLD_415, self::OLD_458)))->import();

        $slugs = CatalogueProduct::query()->orderBy('legacy_id')->pluck('slug', 'legacy_id')->all();
        $this->assertSame([415 => self::NEW_415, 458 => self::NEW_458, 500 => 'tent-other'], $slugs);
    }

    public function test_a_refreshed_dump_that_already_carries_the_new_form_passes_through(): void
    {
        (new CatalogueImporter($this->dump(self::NEW_415, self::NEW_458)))->import();

        $this->assertSame(
            [self::NEW_415, self::NEW_458],
            CatalogueProduct::query()->whereIn('legacy_id', [415, 458])->orderBy('legacy_id')->pluck('slug')->all(),
        );
    }

    public function test_the_two_retired_forms_are_the_byte_exact_forms_of_the_sql_file(): void
    {
        $this->assertSame(self::OLD_458, "kotelok-fire-maple--FMC-\xD0\xA5202-1-7L");
        $this->assertNull(RenamedProductSlugs::movedTo(strtolower(self::OLD_415)), 'movedTo() normalises nothing: it is byte for byte. The registry does one NAMED normalisation of the key for the frozen maps (movedToByKey(): lower case, Cyrillic "х" as "x", letters and digits only), deliberate and limited, and the controller asks it too');
        $this->assertSame(self::NEW_415, RenamedProductSlugs::movedTo(self::OLD_415));
    }

    public function test_the_new_forms_answer_200_in_both_languages_and_the_retired_ones_301(): void
    {
        $this->product(self::NEW_415);
        $this->product(self::NEW_458);

        foreach ([self::NEW_415, self::NEW_458] as $slug) {
            $this->get($this->at('/product/'.rawurlencode($slug).'/'))->assertOk();
            $this->get($this->at('/ru/product/'.rawurlencode($slug).'/'))->assertOk();
        }

        foreach ([[self::OLD_415, self::NEW_415], [self::OLD_458, self::NEW_458]] as [$old, $new]) {
            $this->get($this->at('/product/'.rawurlencode($old).'/'))
                ->assertStatus(301)->assertRedirect($this->at('/product/'.$new.'/'));
            $this->get($this->at('/ru/product/'.rawurlencode($old).'/'))
                ->assertStatus(301)->assertRedirect($this->at('/ru/product/'.$new.'/'));
        }
    }

    public function test_a_retired_form_is_a_404_when_the_product_is_not_published(): void
    {
        $this->product(self::NEW_415, published: false);

        $this->get($this->at('/product/'.rawurlencode(self::OLD_415).'/'))->assertNotFound();
    }

    public function test_every_snapshot_product_address_is_a_published_slug_of_ours(): void
    {
        $slugs = $this->snapshotSlugs();
        $this->assertCount(151, $slugs);
        foreach ($slugs as $slug) {
            $this->product($slug);
        }
        $this->product('draft-not-in-snapshot', published: false);

        $result = (new SnapshotSlugGuard)->compare($this->snapshot());

        $this->assertSame([], $result['missing'], 'in the snapshot, not in our published products');
        $this->assertSame([], $result['extra'], 'ours, not in the snapshot');
    }

    public function test_a_renamed_slug_is_reported_by_name_in_both_directions(): void
    {
        $slugs = $this->snapshotSlugs();
        foreach ($slugs as $slug) {
            $this->product($slug === self::NEW_415 ? self::OLD_415 : $slug);
        }

        $result = (new SnapshotSlugGuard)->compare($this->snapshot());

        $this->assertSame([self::NEW_415], $result['missing']);
        $this->assertSame([self::OLD_415], $result['extra']);

        $report = (new SnapshotSlugGuard)->report($this->snapshot());
        $this->assertFalse($report->ok);
        $this->assertContains('[MISMATCH] у знімку є, у нас немає: '.self::NEW_415, $report->lines);
        $this->assertContains('[MISMATCH] у нас є, у знімку немає: '.self::OLD_415, $report->lines);
    }

    public function test_a_difference_of_case_alone_is_a_mismatch(): void
    {
        foreach ($this->snapshotSlugs() as $slug) {
            $this->product($slug === self::NEW_415 ? strtoupper($slug) : $slug);
        }

        $result = (new SnapshotSlugGuard)->compare($this->snapshot());

        $this->assertSame([self::NEW_415], $result['missing']);
        $this->assertSame([strtoupper(self::NEW_415)], $result['extra']);
    }
}
