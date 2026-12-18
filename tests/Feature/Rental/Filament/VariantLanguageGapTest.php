<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-547: the admin SAYS which used variants have no Ukrainian name (the product card) and whether the variant a unit
 * names has one (the unit card). Nothing is translated or written; the storefront label is untouched.
 */
class VariantLanguageGapTest extends TestCase
{
    use RefreshDatabase;

    private const GAP = 'Українська назва відсутня у б/в-варіантів';

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug = 'p547'): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function variant(CatalogueProduct $p, string $condition, ?string $uk, ?string $ru, int $sort = 1): CatalogueProductVariant
    {
        $v = CatalogueProductVariant::create(['catalogue_product_id' => $p->id, 'condition' => $condition, 'is_available' => true, 'sort' => $sort]);
        if ($uk !== null) {
            $v->translations()->create(['locale' => 'uk', 'name' => $uk]);
        }
        if ($ru !== null) {
            $v->translations()->create(['locale' => 'ru', 'name' => $ru]);
        }

        return $v;
    }

    private function html(CatalogueProduct $p): string
    {
        $r = $this->get(CatalogueProductResource::getUrl('edit', ['record' => $p]));
        $r->assertOk();

        return html_entity_decode($r->getContent());
    }

    public function test_the_product_card_counts_the_used_variants_without_ukrainian_and_names_them(): void
    {
        $p = $this->product();
        $this->variant($p, 'used', null, 'Цвет: хаки', 1);
        $this->variant($p, 'used', 'колір: хакі', 'Цвет: хаки', 2);
        // a blank uk row: counted as lacking; its storefront label is null (the label function's own rule), so "№ id"
        $blank = $this->variant($p, 'used', '   ', 'Цвет: песок', 3);
        $this->variant($p, 'new', null, 'новый', 4);

        $html = $this->html($p);

        $this->assertStringContainsString(self::GAP.': 2 з 3 (Цвет: хаки; № '.$blank->id.')', $html);
    }

    public function test_the_number_is_counted_not_written_a_translation_added_lowers_it(): void
    {
        $p = $this->product();
        $a = $this->variant($p, 'used', null, 'Цвет: хаки', 1);
        $this->variant($p, 'used', null, 'Цвет: песок', 2);
        $this->assertStringContainsString(self::GAP.': 2 з 2', $this->html($p));

        $a->translations()->create(['locale' => 'uk', 'name' => 'колір: хакі']);

        $html = $this->html($p->fresh());
        $this->assertStringContainsString(self::GAP.': 1 з 2 (Цвет: песок)', $html);
        $this->assertStringNotContainsString('2 з 2', $html);
    }

    public function test_when_every_used_variant_has_ukrainian_the_card_says_so_and_warns_of_nothing(): void
    {
        $p = $this->product();
        $this->variant($p, 'used', 'колір: хакі', 'Цвет: хаки');

        $html = $this->html($p);

        $this->assertStringContainsString('Усі б/в-варіанти (1) мають українську назву.', $html);
        $this->assertStringNotContainsString(self::GAP, $html);
    }

    public function test_a_product_without_used_variants_says_nothing_about_them(): void
    {
        $p = $this->product();
        $this->variant($p, 'new', null, 'новый');

        $html = $this->html($p);

        $this->assertStringNotContainsString(self::GAP, $html);
        $this->assertStringNotContainsString('мають українську назву', $html);
    }

    public function test_the_russian_fallback_and_the_rows_are_untouched_by_showing_the_gap(): void
    {
        $p = $this->product();
        $v = $this->variant($p, 'used', null, 'Цвет: хаки');

        $this->html($p);

        $this->assertSame(['ru'], $v->translations()->pluck('locale')->all());
    }

    private function unitOf(CatalogueProduct $p, ?CatalogueProductVariant $v): FleetUnit
    {
        $depot = Location::create(['code' => 'p547', 'name' => 'P547', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);

        return FleetUnit::create([
            'catalogue_product_id' => $p->id, 'inventory_no' => 'u-'.$p->slug, 'catalogue_product_variant_id' => $v?->id,
            'current_location_id' => $depot->id, 'status' => 'ready', 'acquired_at' => '2024-05-01',
        ]);
    }

    public function test_the_unit_card_warns_for_a_chosen_variant_without_ukrainian_and_not_for_one_with(): void
    {
        $p = $this->product();
        $bare = $this->variant($p, 'used', null, 'Цвет: хаки', 1);
        $named = $this->variant($p, 'used', 'колір: хакі', 'Цвет: хаки', 2);
        $unit = $this->unitOf($p, null);

        $page = Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertDontSee('немає української назви')
            ->fillForm(['catalogue_product_variant_id' => $bare->id])
            ->assertSee('У цього варіанта немає української назви')
            ->assertSee('Цвет: хаки')
            ->fillForm(['catalogue_product_variant_id' => $named->id])
            ->assertDontSee('немає української назви');
        $this->assertNotNull($page);
    }

    public function test_the_unit_card_warns_about_a_saved_new_variant_too(): void
    {
        $p = $this->product();
        // P-556: 'новый' alone reduces to the bare state, i.e. no label; the fixture needs a real Russian name.
        $new = $this->variant($p, 'new', null, 'Цвет: хаки');
        $unit = $this->unitOf($p, $new);

        Livewire::test(EditFleetUnit::class, ['record' => $unit->getKey()])
            ->assertSee('У цього варіанта немає української назви');
    }

    public function test_the_unit_card_over_http_shows_the_warning_for_the_saved_variant(): void
    {
        $p = $this->product();
        $bare = $this->variant($p, 'used', null, 'Цвет: хаки');
        $unit = $this->unitOf($p, $bare);

        $this->get('/admin/fleet-units/'.$unit->id.'/edit')->assertOk()->assertSee('немає української назви');
    }
}
