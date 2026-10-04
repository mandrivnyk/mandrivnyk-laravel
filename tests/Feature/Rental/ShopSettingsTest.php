<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-93-shop-settings.md: the five general settings of the rental shop.
 */
class ShopSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function valid(array $over = []): array
    {
        return array_merge([
            'name_uk' => null,
            'name_ru' => 'Туристический прокат Mandrivnyk',
            'phone' => 'тел. 093 662 49 36',
            'sender_email' => 'shop@mandrivnyk.kiev.ua',
            'hours_mode' => 'days',
            'hours_days' => ['1', '2', '3', '4', '5'],
            'hours_from' => '10:00',
            'hours_to' => '19:00',
            'order_number_format' => '#100{$order.id}',
        ], $over);
    }

    public function test_the_legacy_values_are_the_starting_ones(): void
    {
        $this->assertSame(1, RentalShopSetting::count());
        $row = RentalShopSetting::current();

        $this->assertSame('Туристический прокат Mandrivnyk', $row->nameIn('ru'));
        $this->assertSame('тел. 093 662 49 36', $row->phone);
        $this->assertSame('shop@mandrivnyk.kiev.ua', $row->sender_email);
        $this->assertSame('days', $row->hours_mode);
        $this->assertSame([1, 2, 3, 4, 5], $row->hours_days);
        $this->assertSame(['10:00', '19:00'], [$row->hours_from, $row->hours_to]);
        $this->assertSame('#100{$order.id}', $row->order_number_format);
    }

    public function test_the_missing_row_is_born_with_the_same_values(): void
    {
        DB::table('rental_shop_settings')->delete();

        $row = RentalShopSetting::current();
        $this->assertSame(RentalShopSetting::DEFAULTS['order_number_format'], $row->order_number_format);
        $this->assertSame(RentalShopSetting::DEFAULT_NAME_RU, $row->nameIn('ru'));
        $this->assertNull($row->nameIn('uk'));
        $this->assertSame([1, 2, 3, 4, 5], $row->hours_days);
        $this->assertSame(1, RentalShopSetting::count());
    }

    public function test_the_five_settings_are_edited_in_the_panel_over_http(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user)->get(ShopSettings::getUrl())->assertOk()->assertSee('Налаштування прокату');

        Livewire::test(ShopSettings::class)
            ->fillForm($this->valid([
                'name_ru' => 'Новий прокат', 'phone' => '050 111 22 33', 'sender_email' => 'info@example.com',
                'hours_days' => ['6', '1'], 'hours_from' => '09:30', 'hours_to' => '17:00',
                'order_number_format' => 'M-{$order.id}',
            ]))
            ->call('save')
            ->assertHasNoFormErrors();

        $row = RentalShopSetting::current();
        $this->assertSame('Новий прокат', $row->nameIn('ru'));
        $this->assertSame('050 111 22 33', $row->phone);
        $this->assertSame('info@example.com', $row->sender_email);
        $this->assertSame([1, 6], $row->hours_days);
        $this->assertSame(['09:30', '17:00'], [$row->hours_from, $row->hours_to]);
        $this->assertSame('M-{$order.id}', $row->order_number_format);
        $this->assertSame(1, RentalShopSetting::count());
    }

    public function test_round_the_clock_is_its_own_answer_not_seven_ticked_days(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm($this->valid(['hours_mode' => 'always']))
            ->call('save')
            ->assertHasNoFormErrors();

        $row = RentalShopSetting::current();
        $this->assertSame('always', $row->hours_mode);
        $this->assertTrue($row->isAlwaysOpen());
        $this->assertSame([1, 2, 3, 4, 5], $row->hours_days, 'the days are not rewritten to seven, nor wiped');
        $this->assertSame(['10:00', '19:00'], [$row->hours_from, $row->hours_to], 'the range is not 00:00 to 23:59');

        // And back: the schedule the owner had is still there.
        Livewire::test(ShopSettings::class)
            ->assertFormSet(['hours_mode' => 'always', 'hours_days' => [1, 2, 3, 4, 5]])
            ->fillForm(['hours_mode' => 'days'])
            ->call('save');
        $row = RentalShopSetting::current();
        $this->assertFalse($row->isAlwaysOpen());
        $this->assertSame([1, 2, 3, 4, 5], $row->hours_days);
    }

    public function test_the_days_state_needs_a_day_and_a_sane_range(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm($this->valid(['hours_days' => []]))->call('save')->assertHasFormErrors(['hours_days']);
        Livewire::test(ShopSettings::class)
            ->fillForm($this->valid(['hours_from' => '25:00']))->call('save')->assertHasFormErrors(['hours_from']);
        Livewire::test(ShopSettings::class)
            ->fillForm($this->valid(['hours_from' => '19:00', 'hours_to' => '10:00']))->call('save')->assertHasFormErrors(['hours_to']);
        // In "always" nobody asks for days at all.
        Livewire::test(ShopSettings::class)
            ->fillForm($this->valid(['hours_mode' => 'always', 'hours_days' => []]))->call('save')->assertHasNoFormErrors();
    }

    public function test_the_format_must_carry_the_number_exactly_once(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach (['#100', '{$order.id}{$order.id}', ''] as $bad) {
            Livewire::test(ShopSettings::class)
                ->fillForm($this->valid(['order_number_format' => $bad]))->call('save')->assertHasFormErrors(['order_number_format']);
        }
        $this->assertSame('#100{$order.id}', RentalShopSetting::current()->order_number_format);
    }

    public function test_the_price_rules_are_not_touched_by_saving(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $before = DB::table('rental_settings')->get()->toJson();

        Livewire::test(ShopSettings::class)->fillForm($this->valid(['name_ru' => 'Інша']))->call('save');

        $this->assertSame($before, DB::table('rental_settings')->get()->toJson());
        $this->assertFalse(Schema::hasColumn('rental_settings', 'name'));
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'name'), 'the name lives in the translations');
    }

    public function test_with_the_role_the_page_opens_and_without_it_it_does_not_and_does_not_save(): void
    {
        // With the role.
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->assertTrue(ShopSettings::canAccess());
        $this->get(ShopSettings::getUrl())->assertOk();

        // Panel access without a role, and with the other role.
        foreach ([User::factory()->staff()->create(), User::factory()->staff()->create(['role' => 'catalogue_only'])] as $user) {
            $this->actingAs($user);
            $this->assertFalse(ShopSettings::canAccess());
            $this->get(ShopSettings::getUrl())->assertForbidden();
            Livewire::test(ShopSettings::class)->assertForbidden();
        }

        $this->assertSame('Туристический прокат Mandrivnyk', RentalShopSetting::current()->nameIn('ru'));
    }

    public function test_a_save_call_without_the_role_changes_nothing(): void
    {
        $manager = User::factory()->fullAccess()->create();
        $other = User::factory()->staff()->create();

        $this->actingAs($manager);
        $component = Livewire::test(ShopSettings::class)->fillForm($this->valid(['name_ru' => 'Підміна']));

        // The role is withdrawn between mount and save.
        $this->actingAs($other);
        $component->call('save');

        $this->assertSame('Туристический прокат Mandrivnyk', RentalShopSetting::current()->nameIn('ru'));
    }
}
