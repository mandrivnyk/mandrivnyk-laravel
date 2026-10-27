<?php

namespace Tests\Feature\Suppliers;

use App\Models\User;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncSuppliers;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-516: the screen where the credentials of a supplier profile are typed.
 *
 * The password used here is plainly fake. The main claim: it never reaches the page - neither in the HTML of a real
 * GET, nor in the state of the Livewire component (which is what travels to the browser in `wire:snapshot`).
 */
class SupplierCredentialsScreenTest extends TestCase
{
    use RefreshDatabase;

    private const FAKE = 'not-a-real-password';

    private function profile(string $code = 'tramp', ?string $password = null): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            'code' => $code, 'name' => 'Profile '.$code, 'auth_type' => 'form', 'auth_login' => 'fake-login',
            'auth_password' => $password, 'auth_extra' => $password === null ? null : ['field' => 'not-a-real-extra'],
        ]);
    }

    private function admin(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function rawPassword(StockSyncSupplier $s): ?string
    {
        return DB::table('stock_sync_suppliers')->where('id', $s->id)->value('auth_password');
    }

    public function test_the_screen_is_in_the_panel_and_opens_over_http(): void
    {
        $this->assertContains(StockSyncSupplierResource::class, Filament::getPanel('admin')->getResources());

        $this->profile();
        $this->actingAs($this->admin())->get(StockSyncSupplierResource::getUrl('index'))->assertOk()->assertSee('Profile tramp');
    }

    public function test_the_password_field_does_not_carry_the_saved_value(): void
    {
        $s = $this->profile('tramp', self::FAKE);
        $cipher = $this->rawPassword($s);
        $this->assertNotSame(self::FAKE, $cipher);

        $html = $this->actingAs($this->admin())->get(StockSyncSupplierResource::getUrl('edit', ['record' => $s]))
            ->assertOk()->assertSee('Пароль збережено')->getContent();
        $this->assertStringNotContainsString(self::FAKE, $html);
        $this->assertStringNotContainsString('not-a-real-extra', $html);
        $this->assertStringNotContainsString($cipher, $html);
        $this->assertStringNotContainsString(substr($cipher, 0, 40), $html);

        $component = Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()]);
        $this->assertNull($component->get('data.new_password'));
        $this->assertStringNotContainsString(self::FAKE, json_encode($component->get('data')));
        $this->assertStringNotContainsString('not-a-real-extra', json_encode($component->get('data')));
    }

    public function test_an_empty_password_field_leaves_the_saved_one_alone(): void
    {
        $s = $this->profile('tramp', self::FAKE);
        $before = $this->rawPassword($s);

        Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()])
            ->fillForm(['auth_login' => 'other-fake-login'])->call('save')->assertHasNoFormErrors();

        $this->assertSame($before, $this->rawPassword($s));
        $this->assertSame(self::FAKE, $s->fresh()->auth_password);
        $this->assertSame('other-fake-login', $s->fresh()->auth_login);
        $this->assertSame(['field' => 'not-a-real-extra'], $s->fresh()->auth_extra);
    }

    public function test_a_typed_password_replaces_the_saved_one(): void
    {
        $s = $this->profile('tramp');

        Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()])
            ->fillForm(['new_password' => self::FAKE, 'new_extra' => '{"password_field":"pass"}'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(self::FAKE, $s->fresh()->auth_password);
        $this->assertSame(['password_field' => 'pass'], $s->fresh()->auth_extra);
        $this->assertNotSame(self::FAKE, $this->rawPassword($s));
    }

    public function test_a_separate_action_erases_and_only_after_confirmation(): void
    {
        $s = $this->profile('tramp', self::FAKE);

        $component = Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()])
            ->mountAction('eraseSecrets');
        $this->assertSame(self::FAKE, $s->fresh()->auth_password, 'mounting the action (the modal) erases nothing');

        $component->callMountedAction();
        $this->assertNull($this->rawPassword($s));
        $this->assertNull($s->fresh()->auth_extra);
        $this->assertSame('fake-login', $s->fresh()->auth_login);
    }

    public function test_the_list_says_whether_the_access_is_there(): void
    {
        $empty = $this->profile('gorgany');
        $full = $this->profile('tramp', self::FAKE);

        $list = Livewire::actingAs($this->admin())->test(ListStockSyncSuppliers::class);
        $list->assertTableColumnStateSet('credentials', 'немає', $empty)->assertTableColumnStateSet('credentials', 'є', $full);

        $empty->update(['auth_password' => self::FAKE]);
        Livewire::actingAs($this->admin())->test(ListStockSyncSuppliers::class)->assertTableColumnStateSet('credentials', 'є', $empty);
    }
}
