<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-191: a unit state is read by a person as a word, and the word has one home, FleetUnitStatus.
 * The literal expectations below are the words the occupancy board showed before the move; they are
 * deliberately typed here a second time, because a test that read them from the enum would pass
 * whatever the enum said.
 */
class FleetUnitStatusWordsTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function unit(string $no, FleetUnitStatus $status): FleetUnit
    {
        $product = CatalogueProduct::firstOrCreate(['slug' => 'tent-a'], ['servicing_days' => 1, 'tracks_units' => true]);

        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $no, 'current_location_id' => $this->location->id, 'status' => $status,
        ]);
    }

    public function test_the_codes_in_the_database_are_the_five_they_were(): void
    {
        $this->assertSame(['ready', 'cleaning', 'recompleting', 'repair', 'written_off'], array_map(fn ($s) => $s->value, FleetUnitStatus::cases()));
    }

    public function test_the_long_words_are_the_ones_the_board_had(): void
    {
        $this->assertSame('готово', FleetUnitStatus::Ready->label());
        $this->assertSame('чистка', FleetUnitStatus::Cleaning->label());
        $this->assertSame('доукомплектація', FleetUnitStatus::Recompleting->label());
        $this->assertSame('ремонт', FleetUnitStatus::Repair->label());
        $this->assertSame('списано', FleetUnitStatus::WrittenOff->label());
    }

    public function test_the_short_words_are_the_ones_the_board_had(): void
    {
        $this->assertNull(FleetUnitStatus::Ready->short());
        $this->assertSame('ЧИСТ', FleetUnitStatus::Cleaning->short());
        $this->assertSame('ДОУК', FleetUnitStatus::Recompleting->short());
        $this->assertSame('РЕМОНТ', FleetUnitStatus::Repair->short());
        $this->assertSame('СПИС', FleetUnitStatus::WrittenOff->short());
    }

    public function test_the_park_column_shows_words_not_codes(): void
    {
        foreach (FleetUnitStatus::cases() as $i => $status) {
            $this->unit('U-'.$i, $status);
        }

        $page = Livewire::test(ListFleetUnits::class);
        foreach (FleetUnit::all() as $unit) {
            $page->assertTableColumnFormattedStateSet('status', $unit->status->label(), $unit);
        }

        $http = $this->get(FleetUnitResource::getUrl('index'))->assertOk()->getContent();
        foreach (FleetUnitStatus::cases() as $status) {
            $this->assertMatchesRegularExpression('/>\s*'.preg_quote($status->label(), '/').'\s*</u', $http, $status->value);
        }
        $this->assertStringNotContainsString('written_off', $http, 'a code stands nowhere on the park list');
    }

    public function test_the_inspection_offers_words_and_stores_codes(): void
    {
        $unit = $this->unit('U-1', FleetUnitStatus::Ready);

        Livewire::test(ListFleetUnits::class)
            ->mountTableAction('inspect', $unit)
            ->assertFormFieldExists('result', 'mountedActionSchema0', fn (Select $field): bool => $field->getOptions() === [
                'ready' => 'готово', 'cleaning' => 'чистка', 'recompleting' => 'доукомплектація', 'repair' => 'ремонт', 'written_off' => 'списано',
            ])
            ->unmountTableAction()
            ->callAction(TestAction::make('inspect')->table($unit), ['result' => 'recompleting'])
            ->assertHasNoActionErrors();

        $this->assertSame('recompleting', DB::table('fleet_units')->where('id', $unit->id)->value('status'), 'the word is shown, the code is stored');
    }

    public function test_no_other_file_writes_a_state_word_as_a_literal(): void
    {
        $words = [];
        foreach (FleetUnitStatus::cases() as $s) {
            $words[] = $s->label();
            if ($s->short() !== null) {
                $words[] = $s->short();
            }
        }
        $home = realpath(app_path('Modules/Rental/Enums/FleetUnitStatus.php'));
        $found = [];
        foreach ([app_path(), resource_path('views')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! preg_match('/\.php$/', $file->getFilename()) || $file->getRealPath() === $home) {
                    continue;
                }
                // P-642: `CategoryIconGuess` is allowed the word «ремонт». It is not a STATE there - it is a
                // word of a section's NAME («Ремонт спорядження»), matched to pick that section's sign. The
                // two meanings share a spelling and nothing else, and reading it from FleetUnitStatus would
                // tie a storefront icon to the lifecycle of a unit of the fleet.
                if (str_ends_with($file->getRealPath(), 'Modules/Sites/Support/CategoryIconGuess.php')) {
                    continue;
                }
                $text = file_get_contents($file->getRealPath());
                foreach ($words as $word) {
                    if (preg_match('/([\'"])'.preg_quote($word, '/').'\1/u', $text)) {
                        $found[] = $file->getRealPath().' => '.$word;
                    }
                }
            }
        }

        $this->assertSame([], $found, 'a state word is written by hand outside FleetUnitStatus; read it from there');
    }
}
