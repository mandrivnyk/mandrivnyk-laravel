<?php

namespace Tests\Feature\Rental\Filament;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Orders\Models\OrderStatusLabel;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Filament\Pages\HowRentalWorks;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-147-how-rental-works.md. The page is text, so the tests are about two things:
 * that it opens for the right people and sits in the menu, and that it does not lie. "Does not
 * lie" is checked against the code: every button the text names is looked up on the real
 * screen (a real HTTP render, or the action object itself), and the unit statuses against
 * {@see FleetUnitStatus}.
 */
class HowRentalWorksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));
    }

    private const URL = '/admin/how-rental-works';

    private function page(?User $user = null): string
    {
        return $this->actingAs($user ?? User::factory()->fullAccess()->create())->get(self::URL)->assertOk()->getContent();
    }

    public function test_the_page_opens_over_http_with_the_seven_parts_in_order(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('Як працює прокат', $html);
        $positions = [];
        foreach (HowRentalWorks::SECTIONS as $key => $heading) {
            $this->assertSame(1, substr_count($html, 'data-how-section="'.$key.'"'), "section {$key} is not on the page exactly once");
            $this->assertStringContainsString($heading, $html);
            $positions[] = strpos($html, 'data-how-section="'.$key.'"');
        }
        $this->assertCount(7, HowRentalWorks::SECTIONS);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'the parts are not in the order of the card');
    }

    public function test_the_page_says_it_describes_the_design_and_not_experience(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('data-how-notice', $html);
        $this->assertStringContainsString('жодне бронювання ще не проходило', $html);
    }

    public function test_every_user_of_the_panel_may_read_it_and_nobody_else(): void
    {
        $this->page(User::factory()->fullAccess()->create());
        $this->page(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));
        $this->page(User::factory()->staff()->create());

        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(self::URL)->assertRedirect('/admin/login');
    }

    public function test_the_menu_has_the_entry_right_before_development(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $groups = array_values(filament()->getNavigation());

        $labels = array_map(fn ($g) => $g->getLabel(), $groups);
        $this->assertSame(['Інструкція', 'Проєкт'], array_slice($labels, -2));
        $this->assertSame(['Як працює прокат'], collect($groups[count($groups) - 2]->getItems())->map(fn ($i) => $i->getLabel())->all());

        $this->get('/admin')->assertOk()->assertSee(self::URL, false);
    }

    public function test_the_menu_entry_is_there_for_the_content_manager_too(): void
    {
        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));
        $labels = collect(filament()->getNavigation())->flatMap(fn ($g) => collect($g->getItems())->map(fn ($i) => $i->getLabel()))->all();

        $this->assertContains('Як працює прокат', $labels);
        $this->assertNotContains('Розробка', $labels);
    }

    public function test_the_unit_statuses_in_the_text_are_the_statuses_in_the_code(): void
    {
        $html = $this->page();
        preg_match_all('/data-unit-status="([a-z_]+)"/', $html, $m);
        $shown = $m[1];
        $all = array_map(fn (FleetUnitStatus $s) => $s->value, FleetUnitStatus::cases());

        $this->assertSame(count($shown), count(array_unique($shown)));
        foreach ($shown as $code) {
            $this->assertContains($code, $all, "the page names a unit status [{$code}] the code does not have");
        }
        // The only status the text leaves out is the one a unit reaches by the "Списати" button.
        $this->assertEqualsCanonicalizing($all, [...$shown, FleetUnitStatus::WrittenOff->value]);
        $this->assertSame(array_keys(HowRentalWorks::inspectionResults()), $shown);
        foreach (HowRentalWorks::inspectionResults() as $code => $word) {
            $this->assertStringContainsString($word, $html);
        }
    }

    public function test_the_inspection_offers_every_status_the_text_names(): void
    {
        // The screen's own select: the codes the text prints beside the words.
        $options = collect(FleetUnitStatus::cases())->map(fn (FleetUnitStatus $s) => $s->value)->all();
        $action = FleetUnitResource::inspectAction();

        $this->assertSame('Оглянути', $action->getLabel());
        foreach (array_keys(HowRentalWorks::inspectionResults()) as $code) {
            $this->assertContains($code, $options);
        }
    }

    public function test_the_order_statuses_the_ladder_names_are_the_ones_the_screen_has(): void
    {
        $html = $this->page();
        $labels = OrderStatusLabel::query()->pluck('name_uk', 'code');

        foreach (['verbal', 'paid', 'issued', 'returned'] as $code) {
            $this->assertStringContainsString($labels[$code], $html, "the ladder names [{$code}] differently from the status labels");
        }
    }

    public function test_the_buttons_of_the_issuance_screen_exist(): void
    {
        $html = $this->page();

        foreach ([
            'Видати' => BookingIssuanceResource::issueAction(),
            'Прийняти назад' => BookingIssuanceResource::receiveAction(),
            'Закріпити річ' => BookingIssuanceResource::pinAction(),
        ] as $label => $action) {
            $this->assertSame($label, $action->getLabel());
            $this->assertStringContainsString($label, $html);
        }
    }

    public function test_every_named_field_and_button_is_on_the_screen_that_the_text_sends_to(): void
    {
        $owner = User::factory()->fullAccess()->create();
        $page = $this->page($owner);

        // screen url => labels the text names on it. Looked up in the rendered screen, not in the code.
        // A label with a trailing "*" is on the screen but only described, not quoted, in the text.
        $named = [
            '/admin/catalogue-products' => ['Створити', 'Товари'],
            '/admin/catalogue-products/create' => [
                'Slug', 'Здається в прокат', 'Опублікований на сайті', 'Категорія', 'Українська', 'Русский',
                'Стежимо за кожною річчю окремо', 'Скільки є, од.', 'Тариф', 'Сходинки тарифу',
            ],
            '/admin/fleet-units' => ['Створити', 'Парк одиниць'],
            '/admin/fleet-units/create' => ['Інвентарний номер*', 'Варіант*', 'Поточне розташування*', 'Дата придбання*'],
            '/admin/orders' => ['Створити', 'Замовлення'],
            '/admin/orders/create' => ['Наявний', 'Новий', 'Додати позицію', 'Статус', 'Видача*', 'Повернення*', 'Кількість*'],
            '/admin/booking-issuance' => ['Статус', 'Видача й повернення'],
        ];
        foreach ($named as $url => $labels) {
            $screen = $this->actingAs($owner)->get($url)->assertOk()->getContent();
            foreach ($labels as $label) {
                $quoted = ! str_ends_with($label, '*');
                $label = rtrim($label, '*');
                $this->assertStringContainsString($label, $screen, "[{$label}] is not on {$url}");
                if ($quoted) {
                    $this->assertStringContainsString($label, $page, "the page does not name [{$label}]");
                }
            }
        }
    }
}
