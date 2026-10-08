<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * docs/tasks/P-149-deposit-rules.md: the rule (ported from
 * `shopProkatProductPolicy::depositPrice()`) and its place in the settings.
 */
class DepositRuleTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    private function rule(): DepositRule
    {
        return RentalShopSetting::current()->depositRule();
    }

    public function test_the_starting_rule_is_the_legacy_one(): void
    {
        $rule = $this->rule();

        $this->assertSame(50, $rule->documentPercent);
        $this->assertSame(['Водійські права', 'Закордонний паспорт (біометричний)'], $rule->documents);
        $this->assertSame(['Готівка', 'Переказ на рахунок'], $rule->forms);
    }

    public function test_omega_2_gives_3800_and_1900(): void
    {
        // legacy_id 478: used 3800, two new 5420 (measured on the dev copy, 2026-10-08)
        $omega = $this->depositProduct('omega-2', ['used' => 3800, 'new' => [5420, 5420]]);

        $deposit = ProductDeposit::for($omega, $this->rule());

        $this->assertSame(3800.0, $deposit->unit);
        $this->assertSame(ProductDeposit::SOURCE_USED, $deposit->source);
        $this->assertSame(1900.0, $this->rule()->withDocument($deposit->unit), 'the half stays: not the full sum');
    }

    public function test_the_base_is_the_used_variant_not_the_new_price_whatever_the_order_of_variants(): void
    {
        $product = $this->depositProduct('order', ['new' => 9000, 'used' => [4000, 3500]]);

        $this->assertSame(3500.0, ProductDeposit::for($product, $this->rule())->unit, 'the lowest used price, as legacy takes the minimum');
    }

    public function test_without_a_used_variant_the_new_one_is_taken_and_it_is_said(): void
    {
        $deposit = ProductDeposit::for($this->depositProduct('n', ['new' => 5420]), $this->rule());

        $this->assertSame(5420.0, $deposit->unit);
        $this->assertTrue($deposit->fellBack);
        $this->assertNotNull($deposit->note());
    }

    public function test_an_unpriced_used_variant_falls_back_like_legacy_does(): void
    {
        $deposit = ProductDeposit::for($this->depositProduct('u', ['used' => [null], 'new' => 700]), $this->rule());

        $this->assertSame(700.0, $deposit->unit);
        $this->assertTrue($deposit->fellBack);
    }

    public function test_nothing_priced_is_unknown_never_zero(): void
    {
        $deposit = ProductDeposit::for($this->depositProduct('none', ['used' => [null]]), $this->rule());

        $this->assertNull($deposit->unit);
        $this->assertNull($deposit->forQuantity(3));
        $this->assertSame(ProductDeposit::SOURCE_NONE, $deposit->source);
    }

    public function test_an_own_deposit_of_the_product_wins_and_zero_is_a_real_zero(): void
    {
        $own = ProductDeposit::for($this->depositProduct('own', ['used' => 3800], ['deposit_amount' => 1000]), $this->rule());
        $zero = ProductDeposit::for($this->depositProduct('zero', ['used' => 3800], ['deposit_amount' => 0]), $this->rule());

        $this->assertSame([1000.0, ProductDeposit::SOURCE_OWN], [$own->unit, $own->source]);
        $this->assertSame(0.0, $zero->unit, 'ADR 0014, deviation 2: an explicit zero is not "inherit"');
    }

    public function test_the_share_is_a_value_from_the_settings_and_the_base_is_not_one(): void
    {
        $product = $this->depositProduct('s', ['used' => 3800, 'new' => 5420]);
        RentalShopSetting::current()->update(['deposit_document_percent' => 25]);

        $rule = $this->rule();
        $this->assertSame(3800.0, ProductDeposit::for($product, $rule)->unit, 'P-152: the base is the used variant, whatever the settings');
        $this->assertSame(1355.0, $rule->withDocument(5420.0));
        $this->assertFalse(property_exists($rule, 'base'));
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'deposit_base'), 'the setting is gone, not hidden');
    }

    public function test_the_rule_is_edited_in_the_settings_over_http_and_validated(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user)->get(ShopSettings::getUrl())->assertOk()->assertSee('Застава: прийнятні документи');

        Livewire::test(ShopSettings::class)
            ->fillForm(['deposit_document_percent' => 40, 'deposit_documents' => ['Паспорт', 'Посвідчення'], 'deposit_forms' => ['Готівка']])
            ->call('save')->assertHasNoFormErrors();

        $rule = $this->rule();
        $this->assertSame([40, ['Паспорт', 'Посвідчення'], ['Готівка']], [$rule->documentPercent, $rule->documents, $rule->forms]);

        Livewire::test(ShopSettings::class)
            ->fillForm(['deposit_document_percent' => 101, 'deposit_documents' => []])
            ->call('save')
            ->assertHasFormErrors(['deposit_document_percent', 'deposit_documents']);
        $this->assertSame(40, $this->rule()->documentPercent, 'a refused save writes nothing');
        Livewire::test(ShopSettings::class)->assertFormFieldDoesNotExist('deposit_base');
    }

    public function test_a_catalogue_product_is_the_only_thing_the_rule_reads(): void
    {
        $this->assertInstanceOf(CatalogueProduct::class, $this->depositProduct('x'));
    }
}
