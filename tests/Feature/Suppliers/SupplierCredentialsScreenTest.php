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

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private const FAKE = 'not-a-real-password';

    private function profile(string $code = 'tramp', ?string $password = null): StockSyncSupplier
    {
        return StockSyncSupplier::create([
            // P-520: the password and the login are shown only for a profile that is fetched by link (the legacy's own rule).
            'code' => $code, 'name' => 'Profile '.$code, 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/price',
            'auth_type' => 'form', 'auth_login' => 'fake-login',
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
        // The key the form has never heard of survives a save; the legacy's own defaults for the three it shows are added.
        $this->assertSame('not-a-real-extra', $s->fresh()->auth_extra['field']);
    }

    public function test_a_typed_password_replaces_the_saved_one(): void
    {
        $s = $this->profile('tramp');

        Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()])
            ->fillForm(['new_password' => self::FAKE, 'auth_extra' => ['password_field' => 'pass']])->call('save')->assertHasNoFormErrors();

        $this->assertSame(self::FAKE, $s->fresh()->auth_password);
        $this->assertSame('pass', $s->fresh()->auth_extra['password_field']);
        $this->assertNotSame(self::FAKE, $this->rawPassword($s));
    }

    public function test_what_was_typed_into_the_password_field_does_not_stay_in_the_page_after_saving(): void
    {
        $s = $this->profile('tramp');

        $component = Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()])
            ->fillForm(['new_password' => self::FAKE])->call('save')->assertHasNoFormErrors();

        $this->assertNull($component->get('data.new_password'), 'the typed secret is stored; the state that travels to the browser must not keep it');
        $this->assertStringNotContainsString(self::FAKE, $component->html());
    }

    public function test_a_separate_action_erases_and_only_after_confirmation(): void
    {
        $s = $this->profile('tramp', self::FAKE);

        $component = Livewire::actingAs($this->admin())->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()])
            ->mountAction('eraseSecrets');
        $this->assertSame(self::FAKE, $s->fresh()->auth_password, 'mounting the action (the modal) erases nothing');

        $component->callMountedAction();
        $this->assertNull($this->rawPassword($s));
        // P-520: erasing is the PASSWORD's own action now. auth_extra is not secret as a whole any more (its three
        // keys are ordinary fields), so wiping it with the password would erase the owner's link pattern as well.
        $this->assertSame(['field' => 'not-a-real-extra'], $s->fresh()->auth_extra);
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
