<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\OrderCardWidth;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-242: the width switch of the order forms (create and edit), the same
 * button and the same `users.order_card_width` as the card's (P-158).
 *
 * Every press here is a real POST to Livewire's update endpoint, as the browser sends it:
 * the answer is all the browser gets, and it carries the component, never the layout.
 *
 * Border of the proof: markup and the stored value. That the wide form reads well on a
 * wide monitor, and that the button is reachable, is seen in a browser.
 */
class OrderFormWidthSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
    }

    private function product(string $slug): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function order(User $by): Order
    {
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
        $line = fn (CatalogueProduct $p): array => ['product_id' => $p->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];

        return (new CreateOrder)($by, $client->id, null, [$line($this->product('a')), $line($this->product('b'))])->order->fresh();
    }

    private function page(User $user, string $url): string
    {
        return $this->actingAs($user)->get($url)->assertOk()->getContent();
    }

    private function snapshotOf(string $html, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        foreach ($m[1] as $raw) {
            $snapshot = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($snapshot, true)['memo']['name'], $component)) {
                return $snapshot;
            }
        }
        $this->fail("no Livewire snapshot of {$component} on the page");
    }

    /** One real POST to Livewire's update endpoint; the answer is all the browser gets. */
    private function press(string $snapshot, string $action): array
    {
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'mountAction', 'params' => [$action, [], []]]]]]],
        )->assertOk();
        $component = $response->json('components.0');

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? ''];
    }

    private function formClass(string $html): string
    {
        preg_match_all('/class="[^"]*\badm-ord-form--(narrow|full)\b[^"]*"/', $html, $m);
        $this->assertCount(1, $m[1], 'exactly one width class on the form');

        return $m[1][0];
    }

    private function cardClass(string $html): string
    {
        preg_match_all('/class="[^"]*\badm-ord-card--(narrow|full)\b[^"]*"/', $html, $m);
        $this->assertCount(1, $m[1], 'exactly one width class on the card');

        return $m[1][0];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function forms(): array
    {
        return ['edit' => ['edit', 'EditOrder'], 'create' => ['create', 'CreateOrder']];
    }

    private function url(string $form, Order $order): string
    {
        return $form === 'edit' ? OrderResource::getUrl('edit', ['record' => $order]) : OrderResource::getUrl('create');
    }

    #[DataProvider('forms')]
    public function test_the_button_is_on_the_form_and_its_label_follows_the_state(string $form, string $component): void
    {
        $user = User::factory()->fullAccess()->create();
        $order = $this->order($user);

        $page = $this->page($user, $this->url($form, $order));
        $this->assertSame('narrow', $this->formClass($page));
        $this->assertStringContainsString('На всю ширину', $page);

        $answer = $this->press($this->snapshotOf($page, $component), 'formWidth');
        $this->assertStringContainsString('Вузько', $answer['html']);
        $this->assertStringNotContainsString('На всю ширину', $answer['html']);
    }

    /**
     * The proof of P-158 applied here: the browser sends one POST and receives only the
     * component (no layout, no `fi-main`). The width has to be in that answer, both ways.
     */
    #[DataProvider('forms')]
    public function test_the_press_changes_the_width_in_the_answer_without_a_new_page(string $form, string $component): void
    {
        $user = User::factory()->fullAccess()->create();
        $order = $this->order($user);
        $page = $this->page($user, $this->url($form, $order));

        $first = $this->press($this->snapshotOf($page, $component), 'formWidth');
        $this->assertStringNotContainsString('fi-main', $first['html'], 'the answer carries no layout: the class cannot live there');
        $this->assertSame('full', $this->formClass($first['html']));
        $this->assertSame('full', $user->fresh()->getRawOriginal('order_card_width'));

        $second = $this->press($first['snapshot'], 'formWidth');
        $this->assertSame('narrow', $this->formClass($second['html']));
        $this->assertSame('narrow', $user->fresh()->getRawOriginal('order_card_width'));
    }

    #[DataProvider('forms')]
    public function test_the_choice_survives_a_reload(string $form, string $component): void
    {
        $user = User::factory()->fullAccess()->create();
        $order = $this->order($user);
        $this->press($this->snapshotOf($this->page($user, $this->url($form, $order)), $component), 'formWidth');

        $this->assertSame('full', $this->formClass($this->page($user->fresh(), $this->url($form, $order))));
    }

    public function test_the_choice_is_one_for_the_form_and_the_card(): void
    {
        $user = User::factory()->fullAccess()->create();
        $order = $this->order($user);
        $view = OrderResource::getUrl('view', ['record' => $order]);

        $this->press($this->snapshotOf($this->page($user, OrderResource::getUrl('edit', ['record' => $order])), 'EditOrder'), 'formWidth');
        $this->assertSame('full', $this->cardClass($this->page($user->fresh(), $view)), 'switched on the form, wide on the card');

        $this->press($this->snapshotOf($this->page($user->fresh(), $view), 'ViewOrder'), 'cardWidth');
        $this->assertSame('narrow', $this->formClass($this->page($user->fresh(), OrderResource::getUrl('edit', ['record' => $order]))), 'switched on the card, narrow on the form');
        $this->assertSame('narrow', $this->formClass($this->page($user->fresh(), OrderResource::getUrl('create'))), 'and on the create form');
    }

    public function test_the_width_belongs_to_one_user(): void
    {
        $mine = User::factory()->fullAccess()->create();
        $other = User::factory()->fullAccess()->create();
        $order = $this->order($mine);

        $this->press($this->snapshotOf($this->page($mine, OrderResource::getUrl('edit', ['record' => $order])), 'EditOrder'), 'formWidth');

        $this->assertSame('narrow', $this->formClass($this->page($other->fresh(), OrderResource::getUrl('edit', ['record' => $order]))));
    }

    public function test_the_page_layout_is_not_asked_for_the_width(): void
    {
        $user = User::factory()->fullAccess()->create();
        $user->order_card_width = OrderCardWidth::Full;
        $user->save();
        $html = $this->page($user, OrderResource::getUrl('edit', ['record' => $this->order($user)]));

        $this->assertStringContainsString('fi-width-full', $html);
        $this->assertStringNotContainsString('fi-width-5xl', $html);
    }

    public function test_full_lifts_the_cap_of_the_blocks_and_narrow_adds_nothing(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-form.css'));

        preg_match('/\.adm-ord-form--full[^{]*\{([^}]*)\}/s', $css, $m);
        $this->assertNotEmpty($m, 'full has a rule');
        $this->assertStringContainsString('max-width: none', $m[1]);
        $this->assertStringNotContainsString('.adm-ord-form--narrow', $css, 'narrow is the form as it was');
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-form.css')), md5_file(public_path('css/app/orders-order-form.css')), 'published copy is current (M-19)');
    }

    /**
     * The absolute number of queries one open of the edit page costs, two saved lines (measured,
     * see the report of P-242). P-392 took twelve of them away: the weekend rule became a
     * constant, so `RentalQuote::for()` and `TariffFactory::make()` no longer read
     * `rental_settings` once each per priced line. 67 -> 55, measured 2026-10-20.
     *
     * 56 since 03.12: filament/filament 5.8.4 -> 5.12.4 added one query to an open of the page. The figure is
     * re-measured, not loosened - the point of this test is that the number does not CREEP, and it is still an
     * exact `assertSame`. One query arriving with four minor versions of the panel is the panel's business;
     * twelve arriving with our code would be ours.
     */
    public function test_the_edit_page_costs_this_many_queries(): void
    {
        $user = User::factory()->fullAccess()->create();
        $order = $this->order($user);
        $this->actingAs($user);
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk();

        $this->assertSame(56, count(DB::getQueryLog()));
    }
}
