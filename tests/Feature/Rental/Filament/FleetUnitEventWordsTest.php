<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-234: the journal of a unit speaks in words. The event words live in FleetUnitEventType::label(), the state
 * words stay in FleetUnitStatus::label() (P-191) and are not written a second time. The literal words below are
 * typed here on purpose: a test that read them from the enum would pass whatever the enum said.
 */
class FleetUnitEventWordsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    private const WORDS = [
        'issued' => 'Видано',
        'returned' => 'Прийнято назад',
        'inspected' => 'Огляд',
        'status_changed' => 'Зміна стану',
        'reinstated' => 'Повернено в парк',
        'pinned' => 'Закріплено за бронню',
        'unpinned' => 'Закріплення знято',
        'dispatched' => 'Передано пошті',
        'sent_back' => 'Клієнт відправив назад',
        'arrived' => 'Прибуло',
        'issue_cancelled' => 'Видачу скасовано',
        'edited' => 'Правка картки',
    ];

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
    }

    private function unit(): FleetUnit
    {
        $location = $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);

        return FleetUnit::create(['catalogue_product_id' => $product->id, 'inventory_no' => 'A-1', 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready]);
    }

    /** Guard of completeness: a kind without a word reddens here, by name. */
    public function test_every_kind_of_event_has_a_word_and_it_is_not_the_code(): void
    {
        $missing = [];
        foreach (FleetUnitEventType::cases() as $case) {
            try {
                $word = $case->label();
            } catch (\UnhandledMatchError) {
                $missing[] = $case->value;

                continue;
            }
            if ($word === '' || $word === $case->value) {
                $missing[] = $case->value;
            }
        }

        $this->assertSame([], $missing, 'kinds of unit event without a word');
    }

    public function test_the_twelve_words_are_these(): void
    {
        $this->assertCount(12, FleetUnitEventType::cases());
        $this->assertSame(self::WORDS, collect(FleetUnitEventType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all());
    }

    /** P-683: every word has an English and a German one, and neither is Ukrainian or the code. */
    public function test_the_words_come_in_the_language_of_the_panel(): void
    {
        foreach (['en', 'de'] as $locale) {
            app()->setLocale($locale);
            foreach (FleetUnitEventType::cases() as $case) {
                $this->assertDoesNotMatchRegularExpression('/\p{Cyrillic}/u', $case->label(), "{$locale}: {$case->value}");
                $this->assertNotSame($case->value, $case->label());
            }
        }
    }

    public function test_the_journal_prints_words_for_all_three_columns_and_no_codes(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $unit = $this->unit();
        foreach (FleetUnitEventType::cases() as $i => $type) {
            FleetUnitEvent::create([
                'fleet_unit_id' => $unit->id, 'location_id' => $this->location->id, 'type' => $type, 'occurred_at' => now()->subMinutes($i),
                'from_status' => FleetUnitStatus::cases()[$i % 5], 'to_status' => FleetUnitStatus::cases()[($i + 1) % 5],
            ]);
        }

        $html = Livewire::test(EventsRelationManager::class, ['ownerRecord' => $unit, 'pageClass' => EditFleetUnit::class])->html();

        foreach (self::WORDS as $code => $word) {
            $this->assertStringContainsString($word, $html);
            $this->assertStringNotContainsString('>'.$code.'<', preg_replace('/\s+/', '', $html) ?? '', "code {$code} printed");
        }
        foreach (['чистка', 'доукомплектація', 'ремонт', 'списано', 'готово'] as $word) {
            $this->assertStringContainsString($word, $html);
        }
        foreach (['written_off', 'recompleting', 'cleaning', 'status_changed', 'issue_cancelled', 'sent_back'] as $code) {
            $this->assertStringNotContainsString($code, $html, "code {$code} leaked into the journal");
        }
    }

    public function test_the_state_words_have_one_home(): void
    {
        $copies = [];
        // P-642: `CategoryIconGuess` writes «ремонт» as a word of a section's NAME («Ремонт спорядження»),
        // not as a state of a unit. One spelling, two subjects; the guess must not read a storefront icon
        // out of the fleet's lifecycle.
        $elsewhere = ['FleetUnitStatus.php', 'CategoryIconGuess.php'];
        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            foreach (["'доукомплектація'", "'чистка'", "'списано'", "'ремонт'", "'готово'"] as $word) {
                if (str_contains($file->getContents(), $word) && ! in_array($file->getFilename(), $elsewhere, true)) {
                    $copies[] = $file->getRelativePathname().' : '.$word;
                }
            }
        }

        $this->assertSame([], $copies, 'state words written outside FleetUnitStatus');
    }

    /**
     * The manager is lazy on the page: a real request proves the route, the access and that the journal manager is mounted;
     * the words themselves come with the Livewire render above.
     */
    public function test_a_real_request_to_the_unit_page_opens_and_has_the_journal(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $unit = $this->unit();

        $response = $this->get(FleetUnitResource::getUrl('edit', ['record' => $unit]));

        $response->assertOk();
        $this->assertStringContainsString('EventsRelationManager', $response->getContent());
    }
}
