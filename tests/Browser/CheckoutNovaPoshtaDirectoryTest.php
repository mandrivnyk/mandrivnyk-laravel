<?php

namespace Tests\Browser;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\Models\NovaPoshtaLoad;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-412: public/js/checkout-delivery.js (P-343, P-353) lives only in the browser: the live `input` handlers, the 200 ms
 * debounce, the fetch into OUR two addresses, the two hidden keys and the note #np-ambiguous. The fast build sees the
 * answers of the routes, never what the page does with them.
 *
 * No network, no key: the directory is SEEDED into our own tables (three loads' worth is not needed, six cities are),
 * and the page asks only /nova-poshta/cities and /nova-poshta/branches of this same application.
 *
 * Two facts about the browser shape every assertion here.
 * - #np-cities and #np-branches are <datalist>: the drop-down is drawn by the browser itself, Selenium cannot click
 *   it. Their <option> nodes are ordinary DOM, so "the list shows" is the options' values, and "pick one" is what the
 *   browser does on a click - set the field's value and send `input`, the only event the script listens to.
 * - Nothing is waited for by the clock. The script debounces 200 ms and the fetch takes its time, so every step waits
 *   for the CONDITION (the options are there, the key is set) and fails after the limit with the state it found.
 *
 * What the card said and the page does not do: the branch field is NOT disabled before a city is chosen and says
 * nothing in words (the script's own header: the fields stay plain text, so a visitor can type all by hand). What
 * really happens without a city is that the branch LIST is empty; that is what is proved here (see the report).
 */
class CheckoutNovaPoshtaDirectoryTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private const BUCHA = '11111111-1111-1111-1111-111111111111';

    private const BUCHACH = '22222222-2222-2222-2222-222222222222';

    private const LISNA_A = '33333333-3333-3333-3333-333333333331';

    private const LISNA_B = '33333333-3333-3333-3333-333333333332';

    private const KAKHOVKA = '44444444-4444-4444-4444-444444444444';

    private const NOTE = '#np-ambiguous';

    private function seedTheDirectory(): void
    {
        $load = NovaPoshtaLoad::create(['finished_at' => now(), 'cities' => 5, 'branches' => 6]);
        foreach ([
            [self::BUCHA, 'Буча', 'Київська'], [self::BUCHACH, 'Бучач', 'Тернопільська'],
            [self::LISNA_A, 'Нова Лісна', 'Київська'], [self::LISNA_B, 'Нова Лісна', 'Київська'],
            [self::KAKHOVKA, 'Нова Каховка', 'Херсонська'],
        ] as [$ref, $name, $area]) {
            NovaPoshtaCity::create(['ref' => $ref, 'name' => $name, 'area' => $area, 'load_id' => $load->id]);
        }
        foreach ([
            ['b1000000-0000-0000-0000-000000000001', self::BUCHA, 1, 'Відділення №1', 'вул. Вокзальна, 1'],
            ['b1000000-0000-0000-0000-000000000002', self::BUCHA, 2, 'Відділення №2', 'вул. Києво-Мироцька, 2'],
            ['b2000000-0000-0000-0000-000000000001', self::BUCHACH, 1, 'Поштомат №77', 'майдан Волі, 7'],
            // the same text twice in one city: a clash the script must not resolve by taking "the first"
            ['b4000000-0000-0000-0000-000000000001', self::KAKHOVKA, 1, 'Відділення №5', 'вул. Перша, 1'],
            ['b4000000-0000-0000-0000-000000000002', self::KAKHOVKA, 2, 'Відділення №5', 'вул. Друга, 2'],
            ['b4000000-0000-0000-0000-000000000003', self::KAKHOVKA, 3, 'Відділення №9', 'вул. Третя, 3'],
        ] as [$ref, $city, $number, $name, $address]) {
            NovaPoshtaBranch::create(['ref' => $ref, 'city_ref' => $city, 'number' => $number, 'name' => $name, 'address' => $address, 'load_id' => $load->id]);
        }
    }

    /** The visitor's path to the delivery step (the same as CheckoutDeliveryBlocksTest, which keeps it private). */
    private function reachTheDeliveryStep(Browser $browser): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('db-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);

        $browser->visit(self::ORIGIN.'/product/db-tent/')
            ->waitFor('[data-cart-add] button');
        $browser->script("document.querySelector('[data-calculator] [name=from]').value = '2031-07-12'; document.querySelector('[data-calculator] [name=to]').value = '2031-07-15';");
        $browser->click('[data-cart-add] button')
            ->waitForLocation('/cart/')
            ->visit(self::ORIGIN.'/checkout/')
            ->type('name', 'Тест Покупець')
            ->type('phone', '+38 (050) 123-45-67')
            ->press('button[type=submit]')
            ->waitForLocation('/checkout/delivery/');
    }

    private function start(Browser $browser): void
    {
        $this->seedTheDirectory();
        $this->viewport($browser, 1280, 900);
        $this->reachTheDeliveryStep($browser);
        $browser->radio('method', 'nova_poshta');
    }

    /** @return list<string> the values of the <option>s of a list: DOM nodes, so the script sees them though the drop-down is the browser's */
    private function listed(Browser $browser, string $list): array
    {
        return $browser->script("return Array.from(document.querySelectorAll('{$list} option')).map(o => o.value);")[0];
    }

    /** Waits for the CONDITION, never for time; on the limit it says what the list held. */
    private function waitForOptions(Browser $browser, string $list, array $expected): void
    {
        $browser->waitUsing(5, 100, fn () => $this->listed($browser, $list) === $expected, "{$list} never held ".json_encode($expected, JSON_UNESCAPED_UNICODE).'; it holds '.json_encode($this->listed($browser, $list), JSON_UNESCAPED_UNICODE));
    }

    /** What a click on a suggestion does in the browser: the field gets the value, and the page hears `input`. */
    private function pick(Browser $browser, string $field, string $value): void
    {
        $browser->script("var f = document.querySelector('{$field}'); f.value = ".json_encode($value, JSON_UNESCAPED_UNICODE)."; f.dispatchEvent(new Event('input', {bubbles: true}));");
    }

    private function key(Browser $browser, string $name): string
    {
        return $browser->script("return document.querySelector('[name={$name}]').value;")[0];
    }

    private function waitForKey(Browser $browser, string $name, string $expected): void
    {
        $browser->waitUsing(5, 100, fn () => $this->key($browser, $name) === $expected, "{$name} never became {$expected}; it is `".$this->key($browser, $name).'`');
    }

    private function look(Browser $browser, string $name): void
    {
        $browser->script("document.querySelector('#checkout-branch-address').scrollIntoView({block: 'center'});");
        $browser->screenshot($name);
    }

    private function noteShown(Browser $browser): bool
    {
        return $browser->element(self::NOTE)->isDisplayed();
    }

    public function test_the_typed_start_of_a_name_brings_the_cities_of_our_table_and_one_is_chosen(): void
    {
        $this->browse(function (Browser $browser) {
            $this->start($browser);

            $this->assertSame([], $this->listed($browser, '#np-cities'), 'before anything is typed the list is empty');

            $browser->type('city', 'Бу');
            // two cities begin with "Бу"; the label carries the region, as the route sends it
            $this->waitForOptions($browser, '#np-cities', ['Буча — Київська обл.', 'Бучач — Тернопільська обл.']);
            $this->assertSame('', $this->key($browser, 'city_ref'), 'a typed start is not a choice: no key yet');
            $this->look($browser, 'checkout-np-city-suggestions');

            $this->pick($browser, '#checkout-city', 'Буча — Київська обл.');
            $this->waitForKey($browser, 'city_ref', self::BUCHA);
            $this->assertSame('Буча', $browser->value('#checkout-city'), 'the field keeps the name, not the label with the region');
            $this->look($browser, 'checkout-np-city-chosen');
        });
    }

    public function test_the_branches_belong_to_the_chosen_city_and_to_no_other(): void
    {
        $this->browse(function (Browser $browser) {
            $this->start($browser);

            // no city: the field stays a plain, usable text field (the script's header says so); what is true is that the list is empty
            $this->assertSame([], $this->listed($browser, '#np-branches'));
            $this->assertTrue($browser->element('#checkout-branch-name')->isEnabled(), 'the page leaves the field usable (not what the card says; see the report)');

            $browser->type('city', 'Бу');
            $this->waitForOptions($browser, '#np-cities', ['Буча — Київська обл.', 'Бучач — Тернопільська обл.']);
            $this->assertSame([], $this->listed($browser, '#np-branches'), 'cities typed, none chosen: still no branches');

            $this->pick($browser, '#checkout-city', 'Буча — Київська обл.');
            $this->waitForOptions($browser, '#np-branches', ['Відділення №1', 'Відділення №2']);
            $this->look($browser, 'checkout-np-branches-of-bucha');

            $this->pick($browser, '#checkout-branch-name', 'Відділення №2');
            $this->assertSame('b1000000-0000-0000-0000-000000000002', $this->key($browser, 'branch_ref'));
            $this->assertSame('вул. Києво-Мироцька, 2', $browser->value('#checkout-branch-address'));

            // ANOTHER city with other branches: the list is replaced, the old pick is forgotten
            $this->pick($browser, '#checkout-city', 'Бучач — Тернопільська обл.');
            $this->waitForKey($browser, 'city_ref', self::BUCHACH);
            $this->waitForOptions($browser, '#np-branches', ['Поштомат №77']);
            $this->assertSame('', $this->key($browser, 'branch_ref'), 'the branch of the old city is not carried to the new one');
            $this->look($browser, 'checkout-np-branches-of-buchach');

            // a branch of the FIRST city is not a branch of this one
            $this->pick($browser, '#checkout-branch-name', 'Відділення №2');
            $this->assertSame('', $this->key($browser, 'branch_ref'));

            // the city is wiped: the list goes with it
            $this->pick($browser, '#checkout-city', '');
            $this->waitForOptions($browser, '#np-branches', []);
            $this->assertSame('', $this->key($browser, 'city_ref'));
        });
    }

    public function test_the_note_of_a_clash_is_shown_when_two_rows_read_alike_and_only_then(): void
    {
        $this->browse(function (Browser $browser) {
            $this->start($browser);

            $this->assertFalse($this->noteShown($browser), 'nothing typed: no note');

            $browser->type('city', 'Нов');
            $clash = 'Нова Лісна — Київська обл.';
            $unique = 'Нова Каховка — Херсонська обл.';
            $this->waitForOptions($browser, '#np-cities', [$unique, $clash, $clash]);
            $this->assertFalse($this->noteShown($browser), 'a list with a clash in it is not yet a clash picked');

            $this->pick($browser, '#checkout-city', $clash);
            $this->assertTrue($this->noteShown($browser), 'two cities read the same: the note says so');
            $this->assertSame('', $this->key($browser, 'city_ref'), 'and NOTHING is taken for the visitor, not the first');
            $this->assertSame($clash, $browser->value('#checkout-city'), 'the text stays as it was');
            $this->assertSame([], $this->listed($browser, '#np-branches'));
            $this->look($browser, 'checkout-np-city-clash');

            $this->pick($browser, '#checkout-city', $unique);
            $this->waitForKey($browser, 'city_ref', self::KAKHOVKA);
            $this->assertFalse($this->noteShown($browser), 'one row for the text: the note is gone');

            $this->waitForOptions($browser, '#np-branches', ['Відділення №5', 'Відділення №5', 'Відділення №9']);
            $this->pick($browser, '#checkout-branch-name', 'Відділення №5');
            $this->assertTrue($this->noteShown($browser), 'two branches read the same: the note again');
            $this->assertSame('', $this->key($browser, 'branch_ref'));
            $this->look($browser, 'checkout-np-branch-clash');

            $this->pick($browser, '#checkout-branch-name', 'Відділення №9');
            $this->assertFalse($this->noteShown($browser));
            $this->assertSame('b4000000-0000-0000-0000-000000000003', $this->key($browser, 'branch_ref'));
        });
    }
}
