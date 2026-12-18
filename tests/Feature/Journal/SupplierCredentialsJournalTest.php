<?php

namespace Tests\Feature\Journal;

use App\Access\Journal\JournalRegistry;
use App\Filament\Pages\Journal;
use App\Models\User;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\CreateStockSyncSupplier;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\EditStockSyncSupplier;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Models\StockSyncSupplierEvent;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-523: replacing or erasing the credentials of a supplier profile leaves a line that is read on the
 * screen of journals. The line is about the FACT (who, when, which profile, which fields by name). The main claim is
 * what the table never holds: no value of a credential, no length, no hash. All values here are plainly fake.
 */
class SupplierCredentialsJournalTest extends TestCase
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

    private const PASSWORD = 'not-a-real-password';

    private const LOGIN = 'fake-login-zz';

    private const URL = 'https://supplier.invalid/fake-entrance';

    private const EXTRA = 'fake-extra-field-name';

    protected function tearDown(): void
    {
        JournalRegistry::fake(null);
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);
    }

    private function profile(array $over = []): StockSyncSupplier
    {
        return StockSyncSupplier::create($over + [
            'code' => 'tramp', 'name' => 'Профіль tramp', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/price',
            'auth_type' => 'form',
        ]);
    }

    private function edit(StockSyncSupplier $s, User $who)
    {
        return Livewire::actingAs($who)->test(EditStockSyncSupplier::class, ['record' => $s->getRouteKey()]);
    }

    /** @return list<object> */
    private function lines(): array
    {
        return DB::table('stock_sync_supplier_events')->orderBy('id')->get()->all();
    }

    public function test_a_replacement_leaves_a_line_with_the_names_of_the_fields(): void
    {
        $admin = $this->admin();
        $s = $this->profile();

        $this->edit($s, $admin)->fillForm([
            'auth_login' => self::LOGIN, 'new_password' => self::PASSWORD, 'auth_url' => self::URL,
            'auth_extra' => ['login_field' => self::EXTRA],
        ])->call('save')->assertHasNoFormErrors();

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame($admin->id, (int) $lines[0]->actor_id);
        $this->assertSame('tramp', $lines[0]->profile_code);
        $this->assertSame('replaced', $lines[0]->type);
        $this->assertNotNull($lines[0]->occurred_at);
        $this->assertSame('Доступи профілю «tramp» замінено: логін, пароль, адреса входу, додаткові параметри', $lines[0]->note);
    }

    public function test_only_the_fields_that_were_touched_are_named(): void
    {
        $admin = $this->admin();
        $s = $this->profile(['auth_login' => self::LOGIN, 'auth_password' => self::PASSWORD]);

        $this->edit($s, $admin)->fillForm(['new_password' => 'another-fake-password'])->call('save');

        $this->assertSame('Доступи профілю «tramp» замінено: пароль', $this->lines()[0]->note);
    }

    public function test_a_save_that_touches_no_credential_writes_nothing(): void
    {
        $s = $this->profile(['auth_login' => self::LOGIN, 'auth_password' => self::PASSWORD]);

        $this->edit($s, $this->admin())->fillForm(['name' => 'Інша назва'])->call('save')->assertHasNoFormErrors();

        $this->assertSame([], $this->lines());
    }

    public function test_retyping_the_same_password_is_not_a_replacement(): void
    {
        $s = $this->profile(['auth_password' => self::PASSWORD]);

        $this->edit($s, $this->admin())->fillForm(['new_password' => self::PASSWORD])->call('save');

        $this->assertSame([], $this->lines());
    }

    public function test_erasing_leaves_a_line_and_only_when_there_was_something_to_erase(): void
    {
        $admin = $this->admin();
        $with = $this->profile(['auth_password' => self::PASSWORD]);

        $this->edit($with, $admin)->callAction('eraseSecrets');

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame('erased', $lines[0]->type);
        $this->assertSame($admin->id, (int) $lines[0]->actor_id);
        $this->assertSame('Доступи профілю «tramp» стерто', $lines[0]->note);

        $this->edit($with->fresh(), $admin)->callAction('eraseSecrets');
        $this->assertCount(1, $this->lines(), 'a second erasure of an empty password changes nothing and says nothing');
    }

    public function test_a_new_profile_with_credentials_is_a_replacement_and_a_blank_one_is_not(): void
    {
        $admin = $this->admin();

        Livewire::actingAs($admin)->test(CreateStockSyncSupplier::class)
            ->fillForm(['code' => 'blank', 'name' => 'Blank'])->call('create');
        $this->assertSame([], $this->lines());

        Livewire::actingAs($admin)->test(CreateStockSyncSupplier::class)
            ->fillForm(['code' => 'fresh', 'name' => 'Fresh', 'source_type' => 'url', 'source_url' => 'https://supplier.invalid/p',
                'auth_type' => 'form', 'auth_login' => self::LOGIN, 'new_password' => self::PASSWORD])->call('create')->assertHasNoFormErrors();

        $this->assertSame(['Доступи профілю «fresh» замінено: логін, пароль'], array_map(fn ($l) => $l->note, $this->lines()));
    }

    public function test_no_value_of_a_credential_is_anywhere_in_the_journal_table(): void
    {
        $admin = $this->admin();
        $s = $this->profile();

        $component = $this->edit($s, $admin)->fillForm([
            'auth_login' => self::LOGIN, 'new_password' => self::PASSWORD, 'auth_url' => self::URL,
            'auth_extra' => ['login_field' => self::EXTRA, 'password_field' => 'fake-pass-field', 'link_pattern' => 'fake-pattern'],
        ])->call('save')->assertHasNoFormErrors();
        $component->callAction('eraseSecrets');
        $this->assertCount(2, $this->lines());

        $stored = $s->fresh();
        $needles = [
            self::PASSWORD, self::LOGIN, self::URL, self::EXTRA, 'fake-pass-field', 'fake-pattern',
            DB::table('stock_sync_suppliers')->where('id', $s->id)->value('auth_password') ?? 'unused-needle',
        ];
        $this->assertSame(self::LOGIN, $stored->auth_login, 'the credentials really were stored, so the search below can find them if they leaked');
        $this->assertSame(self::EXTRA, $stored->auth_extra['login_field']);

        // The whole table, every column, as one text: the dump is what an attacker with a backup reads.
        $dump = json_encode(DB::table('stock_sync_supplier_events')->get()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (array_slice($needles, 0, 7) as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
        $this->assertStringNotContainsString(md5(self::PASSWORD), $dump);
        $this->assertStringNotContainsString(sha1(self::PASSWORD), $dump);
        $this->assertStringNotContainsString(hash('sha256', self::PASSWORD), $dump);
        // A length or any other number cannot be searched for as a needle, so the words are pinned exactly: a line
        // is the sentence of the names and nothing after it.
        $this->assertSame(
            ['Доступи профілю «tramp» замінено: логін, пароль, адреса входу, додаткові параметри', 'Доступи профілю «tramp» стерто'],
            DB::table('stock_sync_supplier_events')->orderBy('id')->pluck('note')->all(),
        );
        $this->assertSame(
            ['id', 'actor_id', 'profile_code', 'type', 'occurred_at', 'note', 'created_at', 'updated_at'],
            Schema::getColumnListing('stock_sync_supplier_events'),
            'a column that could hold a value must not appear without this test being read again',
        );
    }

    public function test_the_journal_is_a_tab_of_the_screen_through_the_registry_alone(): void
    {
        $admin = $this->admin();
        $s = $this->profile();
        $this->edit($s, $admin)->fillForm(['new_password' => self::PASSWORD])->call('save');

        $this->assertContains('suppliers', array_map(fn ($x) => $x->key(), JournalRegistry::sources()));

        $page = Livewire::actingAs($admin)->test(Journal::class)->set('tab', 'suppliers');
        $entries = $page->instance()->entries();
        $this->assertSame(1, $entries->total());
        $entry = $entries->items()[0];
        $this->assertSame('Власниця Олена', $entry->actor);
        $this->assertSame('Профіль «Профіль tramp»', $entry->subject);
        $this->assertSame('Доступи профілю «tramp» замінено: пароль', $entry->text);

        $this->actingAs($admin)->get(Journal::getUrl().'?tab=suppliers')->assertOk()->assertSee('Постачальники')
            ->assertDontSee(self::PASSWORD);
    }

    public function test_a_line_outlives_its_profile_and_is_not_edited(): void
    {
        $admin = $this->admin();
        $s = $this->profile(['auth_password' => self::PASSWORD]);
        $this->edit($s, $admin)->callAction('eraseSecrets');
        $s->delete();

        $page = Livewire::actingAs($admin)->test(Journal::class)->set('tab', 'suppliers');
        $this->assertSame('Профіль «tramp» (вже видалений)', $page->instance()->entries()->items()[0]->subject);

        $this->expectException(\LogicException::class);
        StockSyncSupplierEvent::query()->first()->update(['note' => 'x']);
    }

    private function deleteThroughTheScreen(StockSyncSupplier $s, User $who): void
    {
        $delete = TestAction::make('deleteProfile')->schemaComponent('form-actions', schema: 'content');
        $this->edit($s, $who)->mountAction($delete)->callMountedAction();
    }

    /** P-535: the structural claim. A foreign key on `profile_code` would take the line with the profile, silently. */
    public function test_a_line_is_not_tied_to_its_profile_by_a_foreign_key(): void
    {
        $this->assertSame([], array_values(array_filter(
            Schema::getForeignKeys('stock_sync_supplier_events'),
            fn ($fk) => in_array('profile_code', $fk['columns'], true),
        )), 'profile_code is a name, not a key: the line outlives the profile');
        $this->assertSame(['actor_id'], array_merge(...array_map(fn ($fk) => $fk['columns'], Schema::getForeignKeys('stock_sync_supplier_events'))));
    }

    public function test_deleting_a_profile_with_credentials_leaves_a_line_that_the_journal_reads(): void
    {
        $admin = $this->admin();
        $s = $this->profile([
            'auth_login' => self::LOGIN, 'auth_password' => self::PASSWORD, 'auth_url' => self::URL,
            'auth_extra' => ['login_field' => self::EXTRA],
        ]);

        $this->deleteThroughTheScreen($s, $admin);

        $this->assertNull(StockSyncSupplier::find($s->id));
        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame($admin->id, (int) $lines[0]->actor_id);
        $this->assertSame('tramp', $lines[0]->profile_code);
        $this->assertSame('deleted', $lines[0]->type);
        $this->assertNotNull($lines[0]->occurred_at);
        $this->assertSame('Профіль «tramp» видалено; у ньому були: логін, пароль, адреса входу, додаткові параметри', $lines[0]->note);

        $page = Livewire::actingAs($admin)->test(Journal::class)->set('tab', 'suppliers');
        $entry = $page->instance()->entries()->items()[0];
        $this->assertSame('Профіль «tramp» (вже видалений)', $entry->subject);
        $this->assertSame('Власниця Олена', $entry->actor);
        $this->assertSame('Профіль видалено', $entry->kind);
        $this->actingAs($admin)->get(Journal::getUrl().'?tab=suppliers')->assertOk()->assertSee('tramp')
            ->assertDontSee(self::PASSWORD)->assertDontSee(self::LOGIN);
    }

    public function test_deleting_a_profile_without_credentials_still_leaves_a_line_and_says_so(): void
    {
        $this->deleteThroughTheScreen($this->profile(), $this->admin());

        $this->assertSame(['Профіль «tramp» видалено; доступів у ньому не було'], array_map(fn ($l) => $l->note, $this->lines()));
    }

    public function test_the_line_about_a_deletion_holds_no_value_of_a_credential(): void
    {
        $s = $this->profile([
            'auth_login' => self::LOGIN, 'auth_password' => self::PASSWORD, 'auth_url' => self::URL,
            'auth_extra' => ['login_field' => self::EXTRA, 'password_field' => 'fake-pass-field', 'link_pattern' => 'fake-pattern'],
        ]);
        $this->deleteThroughTheScreen($s, $this->admin());

        $dump = json_encode(DB::table('stock_sync_supplier_events')->get()->all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([self::PASSWORD, self::LOGIN, self::URL, self::EXTRA, 'fake-pass-field', 'fake-pattern', md5(self::PASSWORD), sha1(self::PASSWORD), hash('sha256', self::PASSWORD)] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
        // A length is not a needle: the sentence is pinned exactly, nothing after the names.
        $this->assertSame(
            ['Профіль «tramp» видалено; у ньому були: логін, пароль, адреса входу, додаткові параметри'],
            DB::table('stock_sync_supplier_events')->pluck('note')->all(),
        );
    }

    public function test_the_confirmation_promises_only_what_goes(): void
    {
        $s = $this->profile();
        $delete = TestAction::make('deleteProfile')->schemaComponent('form-actions', schema: 'content');
        $this->edit($s, $this->admin())->mountAction($delete)
            ->assertMountedActionModalSee('Видалити профіль «Профіль tramp»?')
            ->assertMountedActionModalSee('журнал його прогонів синхронізації')
            ->assertMountedActionModalSee('Запис у журналі доступів лишиться')
            ->assertMountedActionModalDontSee('разом із його журналом');
        $this->assertNotNull(StockSyncSupplier::find($s->id), 'the confirmation alone deletes nothing');
        $this->assertSame([], $this->lines(), 'nor does it write');
    }
}
