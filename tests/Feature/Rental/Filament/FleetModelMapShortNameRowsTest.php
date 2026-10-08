<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\FleetModelMapScreen;
use App\Modules\Rental\Fleet\Sheet\FleetModelMapRows;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-143: rows with an empty quantity ("the sheet cannot count", P-125) are listed too. They give a
 * short name and never units. The map and the proposal are temp files; the real
 * docs/migration/fleet-model-map.tsv must come out of every test byte for byte as it went in.
 */
class FleetModelMapShortNameRowsTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private const HEAD = "# Шапка\nsheet\tmodel\tproduct_id\tcandidate\n";

    private string $dir;

    private string $map;

    private string $realHash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->realHash = hash_file('sha256', base_path('docs/migration/fleet-model-map.tsv'));
        $this->dir = sys_get_temp_dir().'/p143-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->map = $this->dir.'/map.tsv';
        config(['fleet.model_map' => $this->map, 'fleet.proposal' => $this->dir.'/p.tsv']);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->realHash, hash_file('sha256', base_path('docs/migration/fleet-model-map.tsv')), 'the real map file was touched');
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function product(string $slug, string $name, array $attrs = []): CatalogueProduct
    {
        $p = CatalogueProduct::create($attrs + ['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => false]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $name]);

        return $p;
    }

    /** @param list<array{0:string,1:string,2:?int}> $models sheet, model, units */
    private function proposal(array $models): void
    {
        $out = "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n";
        foreach ($models as [$sheet, $model, $units]) {
            $out .= "{$sheet}\tg\t{$model}\t".($units ?? '')."\t1\t#1\t#1\n";
        }
        file_put_contents($this->dir.'/p.tsv', $out);
    }

    private function key(string $sheet, string $model): string
    {
        return FleetModelMapScreen::field("{$sheet}\t{$model}");
    }

    public function test_rows_without_a_quantity_are_listed_and_marked_as_giving_a_name_only_over_http(): void
    {
        $this->proposal([['Палатки', 'Alfa 2', 2], ['Рюкзаки', 'Aether 85', null], ['Спальники', 'Зеро', 0]]);
        file_put_contents($this->map, self::HEAD."Палатки\tAlfa 2\t\t\nРюкзаки\tAether 85\t\t\nСпальники\tЗеро\t\t\n");

        $this->get(FleetModelMapScreen::getUrl())
            ->assertOk()
            ->assertSee('Рюкзаки / Aether 85')
            ->assertSee('без кількості в аркуші: дасть лише коротку назву, одиниць не створить')
            ->assertSee('Моделей без товару: 2, з них 1 без кількості')
            ->assertSee('Палатки / Alfa 2')
            ->assertSee('дасть одиниць: 2')
            ->assertDontSee('Зеро');
    }

    public function test_rows_with_units_come_first_and_the_zero_row_is_still_not_listed(): void
    {
        $this->proposal([['Рюкзаки', 'Aether 85', null], ['Палатки', 'Alfa 2', 2], ['Палатки', 'Nil', 0]]);
        file_put_contents($this->map, self::HEAD."Рюкзаки\tAether 85\t\t\nПалатки\tAlfa 2\t\t\nПалатки\tNil\t\t\n");

        $screen = app(FleetModelMapRows::class)->build($this->dir.'/p.tsv', $this->map);

        $this->assertSame(['Alfa 2', 'Aether 85'], array_column($screen['rows'], 'model'));
        $this->assertSame([false, true], array_column($screen['rows'], 'short_name_only'));
        $this->assertSame(1, $screen['withUnits']);
        $this->assertSame(1, $screen['shortOnly']);
    }

    public function test_the_candidate_of_such_a_row_carries_the_three_numbers_from_the_catalogue(): void
    {
        $live = $this->product('atmos-50', 'Рюкзак Atmos 50', ['is_published' => true]);
        foreach ([1, 2] as $i) {
            CatalogueProductVariant::create(['catalogue_product_id' => $live->id, 'condition' => 'new', 'is_available' => true, 'sort' => $i, 'legacy_id' => 500 + $i]);
        }
        $loc = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $orderId = $this->realOrderId();
        for ($i = 0; $i < 5; $i++) {
            RentalBooking::create([
                'order_id' => $orderId, 'catalogue_product_id' => $live->id, 'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
                'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => BookingStatus::Paid, 'channel' => 'site',
                'pickup_location_id' => $loc->id, 'return_location_id' => $loc->id,
            ]);
        }
        $dead = $this->product('atmos-50-x', 'Рюкзак Atmos 50 дубль', ['is_published' => false]);
        $this->proposal([['Рюкзаки', 'Atmos 50', null]]);
        file_put_contents($this->map, self::HEAD."Рюкзаки\tAtmos 50\t\t{$live->id},{$dead->id}\n");

        $this->get(FleetModelMapScreen::getUrl())->assertOk()
            ->assertSee("Кандидат машини: товар {$live->id}", false)
            ->assertSee('варіантів: 2')->assertSee('бронювань: 5')
            ->assertSee("Кандидат машини: товар {$dead->id}", false)
            ->assertSee('НЕ опублікований')->assertSee('бронювань: 0');
    }

    public function test_a_row_without_a_candidate_stays_and_says_so(): void
    {
        $this->proposal([['Рюкзаки', 'Aether 85', null]]);
        file_put_contents($this->map, self::HEAD."Рюкзаки\tAether 85\t\t\n");

        $this->get(FleetModelMapScreen::getUrl())->assertOk()
            ->assertSee('Рюкзаки / Aether 85')->assertSee('Кандидата машина не знайшла.');
    }

    public function test_the_candidate_is_not_put_into_the_choice_and_saving_without_a_choice_writes_nothing(): void
    {
        $c = $this->product('atmos-50', 'Рюкзак Atmos 50');
        $this->proposal([['Рюкзаки', 'Atmos 50', null]]);
        $text = self::HEAD."Рюкзаки\tAtmos 50\t\t{$c->id}\n";
        file_put_contents($this->map, $text);

        Livewire::test(FleetModelMapScreen::class)
            ->assertSet('data.'.$this->key('Рюкзаки', 'Atmos 50'), null)
            ->call('save');

        $this->assertSame($text, file_get_contents($this->map));
    }

    public function test_saving_such_a_row_writes_the_file_creates_no_units_and_apply_sets_the_short_name_only(): void
    {
        $pack = $this->product('atmos-50', 'Рюкзак Atmos 50');
        $this->proposal([['Рюкзаки', 'Atmos 50', null]]);
        $before = self::HEAD."Рюкзаки\tAtmos 50\t\t{$pack->id}\n";
        file_put_contents($this->map, $before);

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('Рюкзаки', 'Atmos 50'), $pack->id)
            ->call('save');

        $this->assertSame(str_replace("Atmos 50\t\t", "Atmos 50\t{$pack->id}\t", $before), file_get_contents($this->map));
        $this->assertSame(0, FleetUnit::query()->count(), 'the screen creates no units');

        Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $code = Artisan::call('rental:fleet:apply-sheet', ['file' => $this->dir.'/p.tsv', '--map' => $this->map, '--apply' => true, '--location' => 'main']);

        $this->assertSame(0, $code, Artisan::output());
        $this->assertSame('Atmos 50', $pack->fresh()->short_name);
        $this->assertSame(0, FleetUnit::query()->count(), 'a row without a quantity never gives units');
        $this->assertFalse((bool) $pack->fresh()->tracks_units);
    }

    public function test_a_decided_row_without_a_quantity_is_listed_with_its_decision_and_can_be_cleared(): void
    {
        $pack = $this->product('atmos-50', 'Рюкзак Atmos 50', ['is_published' => true]);
        $this->proposal([['Рюкзаки', 'Atmos 50', null]]);
        file_put_contents($this->map, self::HEAD."Рюкзаки\tAtmos 50\t{$pack->id}\t\n");

        $this->get(FleetModelMapScreen::getUrl())->assertOk()
            ->assertSee('Вже зіставлено: 1')->assertSee('без кількості в аркуші')->assertSee("товар {$pack->id}");

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('Рюкзаки', 'Atmos 50'), null)
            ->call('save');

        $this->assertSame(self::HEAD."Рюкзаки\tAtmos 50\t\t\n", file_get_contents($this->map));
    }

    public function test_the_empty_state_is_not_shown_while_only_such_rows_remain(): void
    {
        $this->proposal([['Рюкзаки', 'Aether 85', null]]);
        file_put_contents($this->map, self::HEAD."Рюкзаки\tAether 85\t\t\n");

        $this->get(FleetModelMapScreen::getUrl())->assertOk()
            ->assertDontSee('немає жодної моделі з кількістю')->assertDontSee('кінець цієї роботи', false);
    }
}
