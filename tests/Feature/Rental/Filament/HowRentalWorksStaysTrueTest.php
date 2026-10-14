<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\DepositActions;
use App\Modules\Rental\Filament\Pages\LostDemandScreen;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\BoardMarks\BoardMarkResource;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource as Issuance;
use App\Modules\Rental\Filament\Resources\Deposits\DepositResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Deposit\DepositTaking;
use App\Modules\Rental\Models\CatalogueProductTranslation;

/**
 * docs/tasks/P-264: the page "Як працює прокат" went stale in five days and said "it does not exist" about things that
 * did. This file ties the page to facts instead of to good memory. It reads the BODY of the rendered page (a real HTTP
 * response with the tags stripped, P-211), never the template source: the template prints codes from a loop, so a scan
 * of the source would be green for a page that shows them (P-182).
 *
 * Three kinds of guard:
 *  - the text names no unit status code in brackets;
 *  - a claim "this is missing" may stand only while the fact behind it holds ({@see self::STANDING_CLAIMS}); the
 *    fact is made true in the test (a stored occupancy), because the test database is empty and a guard that waits
 *    for rows would wait for ever;
 *  - what the text names (menus, buttons) is read from the screens' own objects, and the sentences that carry the
 *    instruction are pinned in the body.
 *
 * Left on the word of the author, no machine checks them: the order of steps in the text, the sentence that the
 * Ukrainian name is required to launch (P-147), the claim that the sheet's future bookings have no importer.
 */
class HowRentalWorksStaysTrueTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private const URL = '/admin/how-rental-works';

    /**
     * A claim of absence => the fact under which it is allowed to stand. Patterns run over the body text of the
     * page. A claim is listed with every wording it has had.
     */
    private const STANDING_CLAIMS = [
        'there is no deposits screen' => [
            'patterns' => ['/екрана застав/u', '/застава ведеться поза системою/u', '/руками,? поза системою/u', '/застав[аи]?[^.]{0,40}екрана немає/u'],
            'holds' => 'depositsScreenIsMissing',
        ],
        'the occupancies table is empty' => [
            'patterns' => ['/occupancies/u', '/ще не пройшла видачі/u', '/жодна бронь ще не/u', '/таблиця зайнятостей порожня/u'],
            'holds' => 'occupanciesAreEmpty',
        ],
    ];

    private function body(?User $user = null): string
    {
        $html = $this->actingAs($user ?? User::factory()->fullAccess()->create())->get(self::URL)->assertOk()->getContent();
        $from = strpos($html, 'class="adm-how"');
        $this->assertNotFalse($from, 'the text of the page is not on the page');
        $text = strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', substr($html, $from)));

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function depositsScreenIsMissing(): bool
    {
        return ! in_array(DepositResource::class, Filament::getPanel('admin')->getResources(), true);
    }

    private function occupanciesAreEmpty(): bool
    {
        return Occupancy::query()->count() === 0;
    }

    /** @return list<string> the claims of absence in the text whose fact does not hold now */
    private function falseClaims(string $body): array
    {
        $false = [];
        foreach (self::STANDING_CLAIMS as $claim => $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (preg_match($pattern, $body) === 1 && ! $this->{$rule['holds']}()) {
                    $false[] = "{$claim} ({$pattern})";
                }
            }
        }

        return $false;
    }

    /** One real issue: a stored occupancy, by the same action the screen calls. */
    private function storeOneIssue(): void
    {
        $this->travelTo('2030-02-06 10:00:00');
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $manager = User::factory()->fullAccess()->create();
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $tent->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 1, 'weekend_mode' => null]);
        $tariff->tiers()->create(['day' => 1, 'price' => 500]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $tent->id, 'inventory_no' => 'U-1', 'size' => null,
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id,
            'quantity' => 1, 'date_from' => '2030-02-10', 'date_to' => '2030-02-13',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
        app(IssueUnit::class)($booking, $unit, $manager);
    }

    public function test_the_text_prints_no_unit_status_code(): void
    {
        $body = $this->body();

        foreach (FleetUnitStatus::cases() as $status) {
            $this->assertStringNotContainsString('('.$status->value.')', $body, "the page prints the code [{$status->value}] of a unit status in brackets");
        }
        // Not only the codes we know: any lower-case snake word in brackets is a code from the base.
        $this->assertSame(0, preg_match('/\([a-z]+(?:_[a-z]+)*\)/', $body), 'the page prints a code in brackets');
        $this->assertStringNotContainsString('код, під яким стан лежить у базі', $body);
    }

    public function test_the_codes_stay_in_the_markup_for_the_check_of_the_states_but_not_in_the_text(): void
    {
        $html = $this->actingAs(User::factory()->fullAccess()->create())->get(self::URL)->assertOk()->getContent();

        preg_match_all('/data-unit-status="([a-z_]+)"/', $html, $m);
        $this->assertGreaterThanOrEqual(4, count($m[1]), 'HowRentalWorksTest reads the states from this attribute');
        $this->assertSame(0, preg_match('#<code>(ready|cleaning|recompleting|repair|written_off)</code>#', $html));
    }

    public function test_no_claim_of_absence_stands_against_a_fact_that_denies_it(): void
    {
        // The test base is empty. The facts the claims deny are made here, not waited for.
        $this->assertTrue($this->occupanciesAreEmpty());
        $this->assertSame([], $this->falseClaims($this->body()));

        $this->storeOneIssue();
        $this->assertFalse($this->occupanciesAreEmpty(), 'the guard needs a stored occupancy to mean anything');
        $this->assertFalse($this->depositsScreenIsMissing(), 'the deposits screen is registered: the claim that it is not has no ground');

        $this->assertSame([], $this->falseClaims($this->body()));
    }

    public function test_the_guard_itself_catches_the_old_sentences(): void
    {
        $this->storeOneIssue();

        $old = 'Екрана застав — таблиця є, екрана немає; застава ведеться поза системою. '
            .'Застава — поки що руками, поза системою. Жодна бронь ще не пройшла видачі в новій системі: occupancies порожня.';

        $caught = $this->falseClaims($old);
        $this->assertNotSame([], $caught);
        $this->assertTrue(collect($caught)->contains(fn ($c) => str_starts_with($c, 'there is no deposits screen')));
        $this->assertTrue(collect($caught)->contains(fn ($c) => str_starts_with($c, 'the occupancies table is empty')));
    }

    public function test_what_the_text_names_is_what_the_screens_are_called(): void
    {
        $body = $this->body();
        $deposit = fn (string $name) => $name === 'take' ? DepositActions::take(fn () => null, fn () => null) : DepositActions::{$name}(fn () => null);

        $named = [
            'the deposits menu' => DepositResource::getNavigationLabel(),
            'take the deposit' => $deposit('take')->getLabel(),
            'return the deposit' => $deposit('return')->getLabel(),
            'withhold the deposit' => $deposit('withhold')->getLabel(),
            'the board' => OccupancyBoard::getNavigationLabel(),
            'the board marks' => BoardMarkResource::getNavigationLabel(),
            'lost demand' => LostDemandScreen::getNavigationLabel(),
            'extend' => Issuance::extendAction()->getLabel(),
            'cancel the booking' => Issuance::cancelAction()->getLabel(),
            'cancel the issue' => Issuance::cancelIssueAction()->getLabel(),
            'offer a replacement' => Issuance::offerAction()->getLabel(),
            'the answer' => Issuance::answerAction()->getLabel(),
            'the money is back' => Issuance::refundAction()->getLabel(),
            'send by post' => Issuance::dispatchAction()->getLabel(),
            'the client sent it back' => Issuance::sendBackAction()->getLabel(),
            'it arrived' => Issuance::confirmArrivalAction()->getLabel(),
            'the booking history' => Issuance::historyAction()->getLabel(),
            'unpin' => Issuance::unpinAction()->getLabel(),
            'the order note' => \App\Modules\Orders\Filament\OrderCardPresenter::NOTE_BUTTON,
            'the roles' => \App\Filament\Resources\Roles\RoleResource::getNavigationLabel(),
            'the users' => \App\Filament\Resources\Users\UserResource::getNavigationLabel(),
        ];
        foreach ($named as $what => $label) {
            $this->assertNotEmpty($label, $what);
            $this->assertStringContainsString($label, $body, "the page does not name [{$label}] ({$what})");
        }
    }

    public function test_the_sentences_that_carry_the_instruction_are_in_the_body(): void
    {
        $body = $this->body();

        foreach ([
            'deposit at the issue' => 'Заставу беруть при видачі, не раніше.',
            'the refusal before the first issue' => 'Поки з замовлення не видано жодної речі, заставу система не візьме й скаже чому',
            'the issue without a deposit is possible' => 'Видача без застави можлива',
            'the status issued issues nothing' => 'Статус «Видано» нічого не видає.',
            'the roleless user' => 'Роль без жодного повноваження у панель не пускає зовсім.',
            'a provisional number' => 'Нове замовлення дістає провізорний номер',
            'the road has no term' => 'Строку в дороги немає',
            'the reason of a cancellation' => 'Потрібні причина і вид відмови',
            'a document is not withheld' => 'Документ утримати не можна',
            'the discount is below the sum' => 'більшою за суму позицій вона бути не може',
            'the channel is corrected with a note' => 'виправлення лишає запис у журналі замовлення',
            'lost demand is not zero' => 'це не «бракувало нуль»',
            'the system moves no money' => 'платежів, повернень на картку чи рахунок система не виконує',
        ] as $what => $sentence) {
            $this->assertStringContainsString($sentence, $body, "the body of the page lost the sentence: {$what}");
        }
    }

    public function test_the_last_section_stays_and_keeps_the_two_things_that_are_still_true(): void
    {
        $body = $this->body();
        $at = strrpos($body, 'Чого ще немає');
        $this->assertNotFalse($at, 'the last section is gone: it is useful exactly when it is true');
        $last = substr($body, $at);

        $this->assertStringContainsString('Перенесені замовлення не редагуються', $last);
        $this->assertStringContainsString('Майбутні броні з таблиці Google ще не перенесено', $last);
    }

    /** The order the screens are looked at on: a real one, with a client, a line and a stored delivery. */
    private function orderOnTheScreens(User $manager, DeliveryMethod $method): Order
    {
        Location::firstOrCreate(['code' => 'shop'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'tent-'.$method->value, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет '.$method->value]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 1, 'weekend_mode' => null]);
        $tariff->tiers()->create(['day' => 1, 'price' => 500]);
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
        $order = (new CreateOrder)($manager, $client->id, null, [['product_id' => $product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1]])->order->fresh();
        $order->forceFill(['delivery_method' => $method->value])->save();

        return $order;
    }

    /** P-274: the names added after P-264 are the names the screens carry, read from the screens and their objects. */
    public function test_the_names_added_by_p_274_are_what_the_screens_are_called(): void
    {
        $manager = User::factory()->fullAccess()->create();
        $body = $this->body($manager);

        // The four ways of taking a deposit, and the one-press return, from the objects.
        foreach (DepositTaking::cases() as $taking) {
            $this->assertStringContainsString($taking->label(), $body, "the page does not name the taking [{$taking->label()}]");
        }
        $returnAll = DepositActions::returnAll(fn () => null, fn () => null)->getLabel();
        $this->assertStringContainsString($returnAll, $body);

        // The sidebar button is Filament's own words.
        foreach (['collapse', 'expand'] as $which) {
            $label = __("filament-panels::layout.actions.sidebar.{$which}.label");
            $this->assertStringNotContainsString('filament-panels::', $label);
            $this->assertStringContainsString($label, $body, "the page does not name [{$label}]");
        }

        // The delivery methods and the section, and the fields that follow the method, on the real edit screen.
        foreach (DeliveryMethod::cases() as $method) {
            $this->assertStringContainsString($method->label(), $body);
        }
        $branch = $this->orderOnTheScreens($manager, DeliveryMethod::NovaPoshtaBranch);
        $edit = $this->actingAs($manager)->get(\App\Modules\Orders\Filament\Resources\Orders\OrderResource::getUrl('edit', ['record' => $branch]))->assertOk()->getContent();
        foreach (['Доставка', 'Спосіб', 'Місто', 'Відділення', 'Адреса відділення', 'Виправити імʼя й телефон поточного'] as $name) {
            $this->assertStringContainsString($name, $edit, "[{$name}] is not on the edit screen");
            $this->assertStringContainsString($name, $body, "the page does not name [{$name}]");
        }
        $this->assertStringContainsString('Адреса доставки', $body);
        $address = $this->orderOnTheScreens($manager, DeliveryMethod::Address);
        $this->assertStringContainsString('Адреса доставки', $this->actingAs($manager)->get(\App\Modules\Orders\Filament\Resources\Orders\OrderResource::getUrl('edit', ['record' => $address]))->assertOk()->getContent());

        // The client link and the dates column on the card.
        $card = $this->actingAs($manager)->get(\App\Modules\Orders\Filament\Resources\Orders\OrderResource::getUrl('view', ['record' => $branch]))->assertOk()->getContent();
        $this->assertStringContainsString('data-client-link', $card);
        foreach (['Клієнт', 'Позиції', 'Строк'] as $name) {
            $this->assertStringContainsString($name, $card, "[{$name}] is not on the order card");
            $this->assertStringContainsString($name, $body);
        }

        // The journal of access: the action called «Журнал» is on both screens the text names.
        $this->assertStringContainsString('Журнал', $this->actingAs($manager)->get('/admin/roles')->assertOk()->getContent());
        $this->assertStringContainsString('Журнал', $this->actingAs($manager)->get('/admin/users')->assertOk()->getContent());
    }

    public function test_the_sentences_of_p_274_that_carry_the_instruction_are_in_the_body(): void
    {
        $body = $this->body();

        foreach ([
            'the receiver pays the carrier' => 'Одержувач платить перевізникові: у суму замовлення доставка не входить.',
            'empty delivery is not pickup' => 'Порожнє означає «не вказано», а не самовивіз.',
            'a second taking is refused and says what is taken' => 'вона відмовить і назве, що вже взято',
            'the sum follows the choice' => 'Сума підставляється за правилом саме для вашого вибору',
            'imported delivery came from legacy' => 'це те, що записала стара система, а не наше припущення',
            'imported pickup count' => '«Самовивіз» стоїть у 1493 із 1707',
            'the access is journalled' => 'Хто, кому й коли дав чи відкликав доступ, записується',
            'the sidebar choice is kept' => 'вибір памʼятає цей браузер',
            'the colour is only a hint' => 'Колір лише підказка, самі дати стоять текстом.',
            'the client card is read-only' => 'картка лише для читання',
        ] as $what => $sentence) {
            $this->assertStringContainsString($sentence, $body, "the body of the page lost the sentence: {$what}");
        }
    }
}
