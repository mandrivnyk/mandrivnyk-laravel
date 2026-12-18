<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\OrderStatusLabelResource;
use App\Modules\Orders\Models\OrderStatusLabel;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\FleetModelMapScreen;
use App\Modules\Rental\Filament\Pages\ModelCapacityScreen;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Filament\Resources\BoardGroups\BoardGroupResource;
use App\Modules\Rental\Filament\Resources\Locations\LocationResource;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalShopSetting;
use Filament\Pages\Dashboard;
use Filament\Schemas\Components\Tabs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-153-settings-section.md: five setup screens leave the main menu for one group,
 * their addresses and access stay, and the settings read as four tabs without mixing the values.
 */
class SetupMenuGroupTest extends TestCase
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

    /** @return array<string, list<string>> group label ('' for the main menu) => item labels in menu order */
    private function menu(User $user): array
    {
        $this->actingAs($user);
        $out = [];
        foreach (filament()->getNavigation() as $group) {
            $out[(string) $group->getLabel()] = collect($group->getItems())->map(fn ($i) => $i->getLabel())->all();
        }

        return $out;
    }

    public function test_the_main_menu_keeps_the_daily_work_and_the_setup_is_one_group(): void
    {
        $menu = $this->menu(User::factory()->fullAccess()->create());

        // P-673: the dashboard is Filament's own page and carries Filament's own word for it - «Інфопанель»
        // in Ukrainian, which is what the panel has always shown a member of staff. This test read
        // 'Dashboard' only because a test used to run in English (see `Tests\TestCase`), so it was
        // describing a screen nobody opens. Ask Filament for the word instead of spelling either.
        $dashboard = (string) Dashboard::getNavigationLabel();
        $main = collect($menu[''] ?? [])->reject(fn ($l) => $l === $dashboard)->sort()->values()->all();
        $expected = ['Каталог', 'Товари', 'Категорії', 'Парк одиниць', 'Видача й повернення', 'Дошка зайнятості', 'Замовлення', 'Застави', 'Клієнти', 'Чого не вистачало', 'Характеристики'];
        sort($expected);
        $this->assertSame($expected, $main, 'the main menu: 11 items besides the dashboard (P-168 added the open deposits, P-194 the list of what was lacking, P-301 the characteristics), was 14');
        $this->assertSame(
            // P-550: the static pages of the site are edited here, after the suppliers.
            // P-631: and after them the pictures of the blog's posts - the same kind of thing, a word of the site.
            ['Налаштування прокату', 'Локації', 'Вкладки дошки', 'Статуси замовлень', 'Позначки дошки', 'Ролі', 'Користувачі', 'Журнал', 'Відповідність моделей', 'Місткість моделей', 'Довідник Нової пошти', 'Постачальники', 'Текстові сторінки', 'Статті блогу'],
            $menu['Наладка']
        );
        $this->assertSame(['', 'Наладка', 'Інструкція', 'Проєкт'], array_keys($menu), 'the group sits before the instruction and the project');
    }

    public function test_the_addresses_of_the_three_resources_are_the_old_ones_and_open(): void
    {
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $group = BoardGroup::create(['name' => 'Намети', 'sort' => 1]);
        $label = OrderStatusLabel::query()->firstOrFail();

        $this->assertSame(url('/admin/locations'), LocationResource::getUrl('index'));
        $this->assertSame(url('/admin/locations/create'), LocationResource::getUrl('create'));
        $this->assertSame(url('/admin/board-groups/create'), BoardGroupResource::getUrl('create'));
        $this->assertSame(url('/admin/order-status-labels'), OrderStatusLabelResource::getUrl('index'));

        $this->actingAs(User::factory()->fullAccess()->create());
        $this->get('/admin/locations')->assertOk();
        $this->get('/admin/locations/create')->assertOk();
        $this->get("/admin/locations/{$location->id}/edit")->assertOk();
        $this->get('/admin/board-groups')->assertOk();
        $this->get('/admin/board-groups/create')->assertOk();
        $this->get("/admin/board-groups/{$group->id}/edit")->assertOk();
        $this->get('/admin/order-status-labels')->assertOk();
        $this->get("/admin/order-status-labels/{$label->getKey()}/edit")->assertOk();
        // The statuses have no create page since P-91; it is not one of the old addresses.
        $this->get('/admin/order-status-labels/create')->assertNotFound();
        $this->get('/admin/fleet-model-map')->assertOk();
        $this->get('/admin/model-capacity')->assertOk();
        $this->get('/admin/shop-settings')->assertOk();
    }

    public function test_access_is_what_it_was_for_each_kind_of_user(): void
    {
        $classes = [
            'settings' => fn () => ShopSettings::canAccess(),
            'locations' => fn () => LocationResource::canViewAny(),
            'board' => fn () => BoardGroupResource::canAccess(),
            'statuses' => fn () => OrderStatusLabelResource::canViewAny(),
            'map' => fn () => FleetModelMapScreen::canAccess(),
            'capacity' => fn () => ModelCapacityScreen::canAccess(),
        ];
        $seen = fn (User $u) => collect($classes)->map(function ($check) use ($u) {
            $this->actingAs($u);

            return $check();
        })->all();

        $this->assertSame(
            ['settings' => true, 'locations' => true, 'board' => true, 'statuses' => true, 'map' => true, 'capacity' => true],
            $seen(User::factory()->fullAccess()->create())
        );
        $this->assertSame(
            ['settings' => false, 'locations' => true, 'board' => false, 'statuses' => false, 'map' => false, 'capacity' => false],
            $seen(User::factory()->staff()->create()),
            'staff without the role: as before (only locations are open to him)'
        );
        $this->assertSame(
            ['settings' => false, 'locations' => true, 'board' => false, 'statuses' => false, 'map' => false, 'capacity' => false],
            $seen(User::factory()->create()),
            'without a role the resource check still says yes on locations: the 403 comes from the panel, over HTTP (LocationHttpTest)'
        );

        $staffMenu = $this->menu(User::factory()->staff()->create());
        $this->assertSame(['Локації'], $staffMenu['Наладка'], 'the group shows a user only what he could open');
    }

    public function test_the_settings_are_six_tabs_in_this_order_and_open_over_http(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $html = $this->get(ShopSettings::getUrl())->assertOk()->getContent();

        $tabs = Livewire::test(ShopSettings::class)->instance()->form->getComponents()[0];
        $this->assertInstanceOf(Tabs::class, $tabs);
        $this->assertSame(
            ['Назва й контакти', 'Години роботи', 'Замовлення', 'Застава', 'Вигляд строку', 'Вигляд списків', 'Акція', 'Закриті дні'],
            collect($tabs->getChildComponents())->map(fn ($t) => $t->getLabel())->all()
        );
        preg_match_all('/fi-tabs-item-label">\s*([^<]+?)\s*</u', $html, $m);
        $this->assertSame(['Назва й контакти', 'Години роботи', 'Замовлення', 'Застава', 'Вигляд строку', 'Вигляд списків', 'Акція', 'Закриті дні'], $m[1], 'the tab bar the person sees');
    }

    public function test_thirteen_different_values_land_each_in_its_own_column_through_the_tabs(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $values = [
            'name_uk' => 'Укр-імя', 'name_ru' => 'Рус-имя',
            'phone' => '000 11 22', 'sender_email' => 'sender@example.com',
            'hours_mode' => 'days', 'hours_days' => ['3', '5'],
            'hours_from' => '07:05', 'hours_to' => '22:40',
            'order_number_format' => 'Q-{$order.id}-Q',
            'deposit_document_percent' => 41,
            'deposit_documents' => ['посвідчення'], 'deposit_forms' => ['переказ'],
        ];

        Livewire::test(ShopSettings::class)->fillForm($values)->call('save')->assertHasNoFormErrors();

        $row = RentalShopSetting::current();
        $this->assertSame(['Укр-імя', 'Рус-имя'], [$row->nameIn('uk'), $row->nameIn('ru')]);
        $this->assertSame(['000 11 22', 'sender@example.com'], [$row->phone, $row->sender_email]);
        $this->assertSame(['days', [3, 5], '07:05', '22:40'], [$row->hours_mode, $row->hours_days, $row->hours_from, $row->hours_to]);
        $this->assertSame('Q-{$order.id}-Q', $row->order_number_format);
        $this->assertSame(
            [41, ['посвідчення'], ['переказ']],
            [(int) $row->deposit_document_percent, $row->deposit_documents, $row->deposit_forms]
        );
    }

    public function test_an_error_in_a_tab_that_is_not_shown_still_stops_the_save(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $before = RentalShopSetting::current()->only(['phone', 'deposit_document_percent']);

        Livewire::test(ShopSettings::class)
            ->fillForm(['phone' => 'changed', 'deposit_document_percent' => 500])
            ->call('save')
            ->assertHasFormErrors(['deposit_document_percent']);

        $this->assertSame($before, RentalShopSetting::current()->only(['phone', 'deposit_document_percent']));
    }
}
