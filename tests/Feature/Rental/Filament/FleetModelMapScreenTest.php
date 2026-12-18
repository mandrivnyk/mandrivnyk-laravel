<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\FleetModelMapScreen;
use App\Modules\Rental\Fleet\Sheet\FleetModelMap;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-133: the model-map screen. The map and the proposal are temp files; the real
 * docs/migration/fleet-model-map.tsv must come out of every run byte for byte as it went in.
 */
class FleetModelMapScreenTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private const HEAD = "# Шапка: попередження про Alfa 2, кандидат 50 мертвий дубль.\n#\nsheet\tmodel\tproduct_id\tcandidate\n";

    private string $dir;

    private string $map;

    private string $realHash;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $real = base_path('docs/migration/fleet-model-map.tsv');
        $this->realHash = hash_file('sha256', $real);
        $this->dir = sys_get_temp_dir().'/p133-'.bin2hex(random_bytes(4));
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

    /** @param list<array{0:string,1:?int}> $models model, units */
    private function proposal(array $models): void
    {
        $out = "sheet\tgroup\tmodel\tunits\tblocks\tfirst_block\tlast_block\n";
        foreach ($models as [$model, $units]) {
            $out .= "Палатки\tg\t{$model}\t".($units ?? '')."\t1\t#1\t#1\n";
        }
        file_put_contents($this->dir.'/p.tsv', $out);
    }

    private function key(string $model): string
    {
        return FleetModelMapScreen::field("Палатки\t{$model}");
    }

    public function test_it_lists_models_with_a_quantity_and_no_product_over_http(): void
    {
        $dead = $this->product('alfa-2-1', 'Прокат палатки Alfa 2 1', ['is_published' => false]);
        $live = $this->product('alfa-2-plus', 'Прокат палатки Alfa 2+1', ['is_published' => true]);
        $this->proposal([['Alfa 2', 2], ['Quiet', null], ['Zero', 0], ['Done', 4]]);
        file_put_contents($this->map, self::HEAD."Палатки\tAlfa 2\t\t{$dead->id}\nПалатки\tQuiet\t\t\nПалатки\tZero\t\t\nПалатки\tDone\t{$live->id}\t\n");

        $this->get(FleetModelMapScreen::getUrl())
            ->assertOk()
            ->assertSee('Alfa 2')
            ->assertSee('дасть одиниць: 2')
            ->assertSee("товар {$dead->id}")
            ->assertSee('НЕ опублікований')
            ->assertSee('варіантів: 0')
            ->assertSee('бронювань: 0')
            ->assertSee('Quiet')
            ->assertDontSee('Zero')
            ->assertSee('Вже зіставлено: 1')
            ->assertSee('закомітити')
            ->assertSee('Перенести у вибір')
            ->assertSee('Зберегти у файл');
    }

    public function test_the_three_numbers_of_a_candidate_are_counted_from_the_catalogue(): void
    {
        $live = $this->product('alfa-2-plus', 'Alfa 2+1', ['is_published' => true]);
        foreach ([1, 2, 3] as $i) {
            CatalogueProductVariant::create(['catalogue_product_id' => $live->id, 'condition' => 'new', 'is_available' => true, 'sort' => $i, 'legacy_id' => 100 + $i]);
        }
        $loc = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $orderId = $this->realOrderId();
        for ($i = 0; $i < 4; $i++) {
            RentalBooking::create([
                'order_id' => $orderId, 'catalogue_product_id' => $live->id, 'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
                'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => BookingStatus::Paid, 'channel' => 'site',
                'pickup_location_id' => $loc->id, 'return_location_id' => $loc->id,
            ]);
        }
        $this->proposal([['Alfa 2', 2]]);
        file_put_contents($this->map, self::HEAD."Палатки\tAlfa 2\t\t{$live->id}\n");

        Livewire::test(FleetModelMapScreen::class)->assertSee('опублікований')->assertSee('варіантів: 3')->assertSee('бронювань: 4');
    }

    public function test_access_is_for_full_access_only(): void
    {
        $this->proposal([['Alfa 2', 2]]);
        file_put_contents($this->map, self::HEAD);
        auth()->logout();
        $this->actingAs(User::factory()->staff()->create());

        $this->get(FleetModelMapScreen::getUrl())->assertForbidden();
    }

    public function test_the_candidate_is_not_put_into_the_choice_and_saving_without_a_choice_writes_nothing(): void
    {
        $dead = $this->product('alfa-2-1', 'Alfa 2 1');
        $this->proposal([['Alfa 2', 2]]);
        $text = self::HEAD."Палатки\tAlfa 2\t\t{$dead->id}\n";
        file_put_contents($this->map, $text);

        Livewire::test(FleetModelMapScreen::class)
            ->assertSet('data.'.$this->key('Alfa 2'), null)
            ->call('save');

        $this->assertSame($text, file_get_contents($this->map));
    }

    public function test_taking_the_candidate_is_a_click_and_saves_nothing_by_itself(): void
    {
        $dead = $this->product('alfa-2-1', 'Alfa 2 1');
        $this->proposal([['Alfa 2', 2]]);
        $text = self::HEAD."Палатки\tAlfa 2\t\t{$dead->id}\n";
        file_put_contents($this->map, $text);

        $c = Livewire::test(FleetModelMapScreen::class)->call('takeCandidate', $this->key('Alfa 2'), $dead->id);
        $c->assertSet('data.'.$this->key('Alfa 2'), $dead->id);
        $this->assertSame($text, file_get_contents($this->map), 'a click only fills the select');

        $c->call('save');
        $this->assertStringContainsString("Палатки\tAlfa 2\t{$dead->id}\t{$dead->id}\n", file_get_contents($this->map));
    }

    public function test_saving_writes_the_same_file_and_every_other_byte_stays(): void
    {
        $a = $this->product('a', 'Alfa 2+1');
        $this->proposal([['Alfa 2', 2], ['Bike 2', 3], ['Omega 2', 1]]);
        $before = self::HEAD."Палатки\tBike 2\t\t36\nПалатки\tAlfa 2\t\t50\nПалатки\tOmega 2\t\t170\n";
        file_put_contents($this->map, $before);

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('Alfa 2'), $a->id)
            ->call('save');

        $after = file_get_contents($this->map);
        $this->assertSame(str_replace("Alfa 2\t\t50", "Alfa 2\t{$a->id}\t50", $before), $after);
        $this->assertStringStartsWith(self::HEAD, $after, 'the header comment survives');
    }

    public function test_the_header_survives_every_edit_and_crlf_endings_are_kept(): void
    {
        $a = $this->product('a', 'Alfa');
        $this->proposal([['Alfa 2', 2], ['Bike 2', 1]]);
        $before = str_replace("\n", "\r\n", self::HEAD."Палатки\tAlfa 2\t\t50\nПалатки\tBike 2\t\t36\n");
        file_put_contents($this->map, $before);

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('Bike 2'), $a->id)
            ->call('save');

        $this->assertSame(str_replace("Bike 2\t\t36", "Bike 2\t{$a->id}\t36", $before), file_get_contents($this->map));
    }

    public function test_a_row_filled_in_the_meantime_is_not_overwritten(): void
    {
        $a = $this->product('a', 'Alfa');
        $b = $this->product('b', 'Other');
        $this->proposal([['Alfa 2', 2]]);
        file_put_contents($this->map, self::HEAD."Палатки\tAlfa 2\t\t\n");

        $c = Livewire::test(FleetModelMapScreen::class)->set('data.'.$this->key('Alfa 2'), $a->id);
        $filled = self::HEAD."Палатки\tAlfa 2\t{$b->id}\t\n";
        file_put_contents($this->map, $filled);
        $c->call('save');

        $this->assertSame($filled, file_get_contents($this->map));
    }

    public function test_several_models_may_name_one_product(): void
    {
        $fisher = $this->product('fisher', 'SOL FISHER');
        $this->proposal([['Fisher 1', 1], ['Fisher 2', 1]]);
        file_put_contents($this->map, self::HEAD."Палатки\tFisher 1\t\t\nПалатки\tFisher 2\t\t\n");

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('Fisher 1'), $fisher->id)
            ->set('data.'.$this->key('Fisher 2'), $fisher->id)
            ->call('save');

        $this->assertSame(self::HEAD."Палатки\tFisher 1\t{$fisher->id}\t\nПалатки\tFisher 2\t{$fisher->id}\t\n", file_get_contents($this->map));
    }

    public function test_a_model_the_file_lacks_is_appended_and_an_unknown_product_is_refused(): void
    {
        $a = $this->product('a', 'Alfa');
        $this->proposal([['New', 2], ['Bike 2', 1]]);
        $text = self::HEAD."Палатки\tBike 2\t\t\n";
        file_put_contents($this->map, $text);

        Livewire::test(FleetModelMapScreen::class)
            ->set('data.'.$this->key('New'), $a->id)
            ->set('data.'.$this->key('Bike 2'), 999999)
            ->call('save');

        $this->assertSame($text."Палатки\tNew\t{$a->id}\t\n", file_get_contents($this->map));
    }

    public function test_the_select_searches_all_190_products(): void
    {
        for ($i = 1; $i <= 190; $i++) {
            $this->product("p{$i}", "Намет номер {$i} Zq".str_pad((string) $i, 3, '0', STR_PAD_LEFT));
        }
        $this->assertSame(190, count(FleetModelMapScreen::search('')));
        $this->assertCount(1, FleetModelMapScreen::search('Zq190'));
        $this->assertStringContainsString('Zq190', array_values(FleetModelMapScreen::search('Zq190'))[0]);
        $this->assertSame(1, count(FleetModelMapScreen::search((string) CatalogueProduct::max('id'))));
    }

    public function test_the_empty_state_says_why(): void
    {
        $a = $this->product('a', 'Alfa');
        $this->proposal([['Alfa 3', 18], ['Quiet', null]]);
        file_put_contents($this->map, self::HEAD."Палатки\tAlfa 3\t{$a->id}\t\nПалатки\tQuiet\t{$a->id}\t\n");

        $this->get(FleetModelMapScreen::getUrl())->assertOk()
            ->assertSee('вже мають товар')->assertSee('кінець цієї роботи', false)
            ->assertSee('Вже зіставлено: 2')->assertSee('Зберегти у файл');

        $this->proposal([['Zero', 0]]);
        $this->get(FleetModelMapScreen::getUrl())->assertOk()->assertSee('немає жодної моделі з кількістю');
    }

    public function test_a_missing_map_file_is_named_not_created(): void
    {
        $this->proposal([['Alfa 2', 2]]);

        $this->get(FleetModelMapScreen::getUrl())->assertOk()->assertSee('Файл не прочитано');
        $this->assertFileDoesNotExist($this->map);
    }

    public function test_the_writer_itself_keeps_a_filled_cell_and_reports_it(): void
    {
        $text = self::HEAD."Палатки\tAlfa 2\t7\t50\nПалатки\tBike 2\t\t36\n";
        file_put_contents($this->map, $text);

        $r = (new FleetModelMap)->assign($this->map, ["Палатки\tAlfa 2" => 9, "Палатки\tBike 2" => 8]);

        $this->assertSame(["Палатки\tAlfa 2"], $r['kept']);
        $this->assertSame(["Палатки\tBike 2"], $r['written']);
        $this->assertSame(self::HEAD."Палатки\tAlfa 2\t7\t50\nПалатки\tBike 2\t8\t36\n", file_get_contents($this->map));
    }
}
