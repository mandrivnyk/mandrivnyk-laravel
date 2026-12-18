<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * P-541 (owner 28.10): the "Variant" list of a fleet unit offers the USED variants of its product only,
 * and two entries that would read alike are told apart by article, else barcode (never price) - only then.
 * What a unit already names stays valid even if it is a new row.
 */
class FleetUnitVariantSelectTest extends TestCase
{
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->depot = Location::create(['code' => 'p541', 'name' => 'P541', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    private function product(string $slug): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function variant(CatalogueProduct $p, string $condition, string $name, array $extra = []): CatalogueProductVariant
    {
        $v = CatalogueProductVariant::create(['catalogue_product_id' => $p->id, 'condition' => $condition, 'is_available' => true, 'sort' => 0] + $extra);
        $v->translations()->create(['locale' => 'uk', 'name' => $name]);

        return $v;
    }

    private function unit(CatalogueProduct $p, ?CatalogueProductVariant $v, string $no = 'u1'): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $p->id, 'inventory_no' => $p->slug.'-'.$no, 'catalogue_product_variant_id' => $v?->id,
            'current_location_id' => $this->depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    public function test_new_variants_are_not_offered_only_used_ones(): void
    {
        $p = $this->product('p541-pair');
        $used = $this->variant($p, 'used', 'намет-тент SOL FISHER б/в', ['price' => 3000]);
        $this->variant($p, 'new', 'намет-тент SOL FISHER новий', ['price' => 4000, 'barcode' => '885']);
        $other = $this->product('p541-other');
        $this->variant($other, 'used', 'чужий б/в');

        $this->assertSame([$used->id => 'намет-тент SOL FISHER'], FleetUnitResource::variantOptions($p->id));
    }

    public function test_two_used_rows_reading_alike_are_told_apart_by_article(): void
    {
        $p = $this->product('p541-article');
        $a = $this->variant($p, 'used', 'Kestrel б/в', ['article' => 'kestrel-SM']);
        $b = $this->variant($p, 'used', 'Kestrel б/в', ['article' => 'kestrel-ML']);

        $this->assertSame([$a->id => 'Kestrel · арт. kestrel-SM', $b->id => 'Kestrel · арт. kestrel-ML'], FleetUnitResource::variantOptions($p->id));
    }

    public function test_the_price_is_not_a_tell_equal_labels_with_different_prices_stay_alike(): void
    {
        $p = $this->product('p541-price');
        $a = $this->variant($p, 'used', 'Fisher б/в', ['price' => 3000]);
        $b = $this->variant($p, 'used', 'Fisher б/в', ['price' => 3500]);

        $this->assertSame([$a->id => 'Fisher', $b->id => 'Fisher'], FleetUnitResource::variantOptions($p->id));
    }

    public function test_without_an_article_the_barcode_tells_them_apart_and_the_article_wins_when_both_exist(): void
    {
        $p = $this->product('p541-barcode');
        $a = $this->variant($p, 'used', 'Fisher б/в', ['barcode' => '111']);
        $b = $this->variant($p, 'used', 'Fisher б/в', ['barcode' => '222']);

        $this->assertSame([$a->id => 'Fisher · ШК 111', $b->id => 'Fisher · ШК 222'], FleetUnitResource::variantOptions($p->id));

        $q = $this->product('p541-both');
        $c = $this->variant($q, 'used', 'Fisher б/в', ['article' => 'A1', 'barcode' => '5']);
        $d = $this->variant($q, 'used', 'Fisher б/в', ['article' => 'A2', 'barcode' => '5']);
        $this->assertSame([$c->id => 'Fisher · арт. A1', $d->id => 'Fisher · арт. A2'], FleetUnitResource::variantOptions($q->id));
    }

    public function test_rows_with_nothing_to_tell_them_apart_stay_alike_no_internal_number(): void
    {
        $p = $this->product('p541-id');
        $a = $this->variant($p, 'used', 'Fisher б/в');
        $b = $this->variant($p, 'used', 'Fisher б/в');

        $this->assertSame([$a->id => 'Fisher', $b->id => 'Fisher'], FleetUnitResource::variantOptions($p->id));
    }

    public function test_labels_that_already_differ_get_no_extra_words(): void
    {
        $p = $this->product('p541-plain');
        $a = $this->variant($p, 'used', 'Розмір: M/L Колір: чорний, б/в', ['article' => '009.1851', 'price' => 100, 'barcode' => '1']);
        $b = $this->variant($p, 'used', 'Розмір: S/M Колір: синій, б/в', ['article' => 'x', 'price' => 200]);
        // Alike pair next to them must not leak its extras to the others.
        $c = $this->variant($p, 'used', 'Однакові б/в', ['article' => 'c1']);
        $d = $this->variant($p, 'used', 'Однакові б/в', ['article' => 'c2']);

        $options = FleetUnitResource::variantOptions($p->id);
        $this->assertSame('Розмір: M/L Колір: чорний', $options[$a->id]);
        $this->assertSame('Розмір: S/M Колір: синій', $options[$b->id]);
        $this->assertSame('Однакові · арт. c1', $options[$c->id]);
        $this->assertSame('Однакові · арт. c2', $options[$d->id]);
    }

    public function test_a_saved_new_variant_stays_valid_in_the_model_the_list_and_the_column(): void
    {
        $p = $this->product('p541-saved');
        $used = $this->variant($p, 'used', 'Перший б/в');
        $new = $this->variant($p, 'new', 'Старе посилання новий');
        $unit = $this->unit($p, $new);

        $this->assertSame($new->id, $unit->fresh()->catalogue_product_variant_id, 'the model accepts it');
        $unit->update(['condition_note' => 'x']);
        $this->assertSame($new->id, $unit->fresh()->catalogue_product_variant_id, 'an update keeps it');

        $options = FleetUnitResource::variantOptions($p->id, $new->id);
        $this->assertSame([$used->id, $new->id], array_keys($options), 'the saved one is kept, so the select does not blank it');
        $this->assertSame('Старе посилання', $options[$new->id]);
        $this->assertArrayNotHasKey($new->id, FleetUnitResource::variantOptions($p->id), 'but it is not OFFERED to anyone else');
        $this->assertSame('Старе посилання', FleetUnitResource::variantLabelOf($unit->load('variant')));

        $this->expectException(LogicException::class);
        $this->unit($this->product('p541-foreign'), $new, 'bad');
    }

    public function test_the_column_and_the_list_say_the_same_thing(): void
    {
        $p = $this->product('p541-column');
        $a = $this->variant($p, 'used', 'Kestrel б/в', ['article' => 'SM']);
        $this->variant($p, 'used', 'Kestrel б/в', ['article' => 'ML']);
        $unit = $this->unit($p, $a);

        $this->assertSame(FleetUnitResource::variantOptions($p->id)[$a->id], FleetUnitResource::variantLabelOf($unit->load('variant')));
    }

    public function test_the_real_edit_screen_and_the_list_page_show_it(): void
    {
        $p = $this->product('p541-http');
        $a = $this->variant($p, 'used', 'Fisher б/в', ['article' => 'F-1']);
        $this->variant($p, 'used', 'Fisher б/в', ['article' => 'F-2']);
        $this->variant($p, 'new', 'Fisher новий', ['article' => 'F-NEW']);
        $unit = $this->unit($p, $a);
        $this->actingAs(User::factory()->fullAccess()->create());

        $edit = $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]))->assertOk()->getContent();
        $this->assertStringContainsString('Fisher · арт. F-1', $edit);
        $this->assertStringContainsString('Fisher · арт. F-2', $edit);
        $this->assertStringNotContainsString('F-NEW', $edit, 'the new row is not offered');

        $this->get(FleetUnitResource::getUrl('index'))->assertOk()->assertSee('Fisher · арт. F-1', false);
    }

    /**
     * The label of the column is told apart from the OTHER used variants of its product, so it needs that set -
     * and the column is drawn once per row. Asking for the set inside the column would be a query per row
     * (P-15, P-36, ADR 0023), which is why the set is eager-loaded for the page as `product.usedVariants`. The
     * suite's query guard (AdminListsTest) watches the products list, the catalogue and the clients, not this
     * one, so the rule is held here, where the column was added.
     *
     * The first render of the screen pays for things that are then memoised for the process - the shop's
     * settings row and the historical peak - so it is rendered ONCE to warm up before anything is measured.
     * Without that the two counts differ by two queries that have nothing to do with the rows.
     */
    public function test_the_column_does_not_ask_a_query_per_row(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $rows = function (string $slug, int $units): void {
            $p = $this->product($slug);
            $v = $this->variant($p, 'used', 'Рядок б/в '.$slug, ['article' => 'a-'.$slug]);
            $this->variant($p, 'used', 'Рядок б/в '.$slug, ['article' => 'b-'.$slug]); // a label that needs telling apart
            for ($i = 1; $i <= $units; $i++) {
                $this->unit($p, $v, 'r'.$i);
            }
        };
        $measure = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(FleetUnitResource::getUrl('index'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $rows('p541-rows-a', 3);
        $measure(); // warm up: the settings row and the peak are asked once per process
        $three = $measure();

        $rows('p541-rows-b', 9);
        $twelve = $measure();

        $this->assertSame($three, $twelve, 'the queries of the list grew with the rows: the column asks per row');
    }
}
