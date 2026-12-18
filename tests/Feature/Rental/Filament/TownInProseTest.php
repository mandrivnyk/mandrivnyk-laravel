<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Filament\Resources\Locations\Pages\EditLocation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Settings\PickupPlace;
use App\Modules\Rental\Settings\TownInProse;
use Database\Seeders\LocationSeeder;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * P-396: the town stands in a case in eight texts of `lang/` and cannot follow the data, so the manager who changes
 * it on the "Локації" screen is told which texts to translate by hand. The list is ONE constant
 * (`TownInProse::KEYS`): the notice prints it and the guard below compares `lang/` with it.
 *
 * The guard looks for the town of the SEEDER, never for a literal of its own (a literal here would be a second
 * list). The seeded address is read through `PickupPlace`; the stem is the name without its last letter, because the
 * texts decline it ("<name>", "<name> in the locative"), so a stem is what all the forms share.
 */
class TownInProseTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
    }

    private function shop(string $address): Location
    {
        return Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => $address, 'is_active' => true]);
    }

    /** @return list<string> */
    private function sentFromSession(): array
    {
        return $this->sentNotifications()
            ->filter(fn (Notification $n) => str_starts_with((string) $n->getTitle(), 'Місто пункту видачі'))
            ->map(fn (Notification $n) => $n->getTitle().' | '.$n->getBody())->values()->all();
    }

    /** @return array<string, string> dotted key => text, for every string in lang/ */
    private function langEntries(): array
    {
        $entries = [];
        foreach ((new Finder)->files()->name('*.php')->in(base_path('lang')) as $file) {
            $locale = basename($file->getPath());
            $name = $file->getBasename('.php');
            foreach (Arr::dot(require $file->getRealPath()) as $key => $text) {
                if (is_string($text)) {
                    $entries["$locale.$name.$key"] = $text;
                }
            }
        }

        return $entries;
    }

    public function test_the_texts_that_name_the_seeded_town_are_exactly_the_list(): void
    {
        $this->seed(LocationSeeder::class);
        $town = PickupPlace::town();
        $this->assertNotNull($town);
        $stem = mb_substr($town, 0, -1);

        $found = array_keys(array_filter($this->langEntries(), fn (string $text) => mb_stripos($text, $stem) !== false));

        $this->assertEqualsCanonicalizing(TownInProse::KEYS, $found, 'a text of lang/ names the town and is not in TownInProse::KEYS (or the list names a text that no longer does)');
        $this->assertCount(8, TownInProse::KEYS);
    }

    public function test_changing_the_town_of_the_shop_location_prints_exactly_the_list(): void
    {
        $shop = $this->shop('м.Буча');
        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(EditLocation::class, ['record' => $shop->getKey()])
            ->fillForm(['address' => 'м.Ірпінь'])
            ->call('save')
            ->assertHasNoFormErrors();

        $sent = $this->sentFromSession();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Ірпінь', $sent[0]);
        $this->assertStringContainsString(TownInProse::sentence(), $sent[0]);

        preg_match_all('/\b(?:uk|ru)\.[a-z_]+(?:\.[a-z_0-9]+)+/', $sent[0], $m);
        $this->assertEqualsCanonicalizing(TownInProse::KEYS, $m[0]);
    }

    public function test_an_edit_that_keeps_the_town_is_silent_even_when_the_prefix_changes(): void
    {
        $shop = $this->shop('м.Буча');
        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(EditLocation::class, ['record' => $shop->getKey()])
            ->fillForm(['address' => 'г. Буча', 'name' => 'Магазин 2'])
            ->call('save');

        $this->assertSame([], $this->sentFromSession());
    }

    public function test_another_location_changing_its_address_is_silent(): void
    {
        $this->shop('м.Буча');
        $other = Location::create(['code' => 'depot', 'name' => 'Склад', 'role' => LocationRole::Storage, 'address' => 'Київ', 'is_active' => true]);
        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(EditLocation::class, ['record' => $other->getKey()])->fillForm(['address' => 'Львів'])->call('save');

        $this->assertSame([], $this->sentFromSession());
    }

    public function test_an_empty_list_is_still_news(): void
    {
        $this->assertStringContainsString('Перелік порожній', TownInProse::sentence([]));
        $this->assertStringNotContainsString('Перелік порожній', TownInProse::sentence());
    }

    public function test_the_edit_page_opens_by_a_real_request(): void
    {
        $shop = $this->shop('м.Буча');
        $this->actingAs(User::factory()->staff()->create());

        $this->get(LocationResource::getUrl('edit', ['record' => $shop]))->assertOk();
    }
}
