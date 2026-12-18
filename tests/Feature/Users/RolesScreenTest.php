<?php

namespace Tests\Feature\Users;

use App\Access\Actions\CreateRole;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Access\UnhomedAbility;
use App\Filament\Pages\Journal;
use App\Filament\Resources\Roles\Pages\CreateRolePage;
use App\Filament\Resources\Roles\Pages\EditRolePage;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Modules\Rental\Models\CurrentShopSetting;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-258 / ADR 0031 items 1, 5, 6: the roles screen. The rules are the actions' (AccessGuardsTest);
 * these tests prove the screen CALLS them with the real user and puts their refusals into words.
 */
class RolesScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test reads the menu WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));

        // The guard counts every holder of full access in the table.
        DB::table('users')->delete();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function refused(string $words): Notification
    {
        return Notification::make()->danger()->title('Не вдалося')->body($words)->persistent();
    }

    private function owner(): User
    {
        return User::factory()->fullAccess()->create();
    }

    public function test_the_screen_has_a_named_place_that_is_not_a_power(): void
    {
        $this->assertSame([RoleResource::class, UserResource::class, Journal::class], PowerLayout::fullAccessOnly());
        $this->assertCount(8, PowerLayout::homes());
        $this->assertNull(PowerLayout::homeOf(RoleResource::class), 'no power owns the roles screen');
        $this->assertTrue(PowerLayout::opensForFullAccess($this->owner(), RoleResource::class));
        $this->assertFalse(PowerLayout::opensForFullAccess(User::factory()->staff()->create(), RoleResource::class));
        $this->assertFalse(PowerLayout::opensForFullAccess(null, RoleResource::class));
        $this->expectException(UnhomedAbility::class);
        PowerLayout::opensForFullAccess($this->owner(), 'App\\Filament\\Pages\\NoSuchScreen');
    }

    public function test_full_access_opens_the_screen_by_address(): void
    {
        $this->actingAs($this->owner());

        $this->get(RoleResource::getUrl('index'))->assertOk()->assertSee('Повний доступ')->assertSee('Вбудована');
        $this->get(RoleResource::getUrl('create'))->assertOk();
        $this->get(RoleResource::getUrl('edit', ['record' => 'catalogue_only']))->assertOk();
    }

    public function test_the_manager_role_does_not_see_the_screen_in_the_menu(): void
    {
        $this->actingAs($this->manager())->get('/admin')->assertOk()->assertDontSee('/admin/roles');
    }

    public function test_full_access_sees_the_screen_in_the_menu_under_the_setup_group(): void
    {
        $this->actingAs($this->owner());
        $menu = collect(filament()->getNavigation())->mapWithKeys(fn ($g) => [(string) $g->getLabel() => collect($g->getItems())->map->getLabel()->all()]);

        $this->assertContains('Ролі', $menu['Наладка']);
        $this->get('/admin')->assertOk()->assertSee('/admin/roles');
    }

    public function test_the_manager_role_cannot_open_it_by_the_direct_address(): void
    {
        $this->actingAs($this->manager());

        $this->get(RoleResource::getUrl('index'))->assertForbidden();
        $this->get(RoleResource::getUrl('create'))->assertForbidden();
        $this->get(RoleResource::getUrl('edit', ['record' => 'catalogue_only']))->assertForbidden();
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(RoleResource::getUrl('index'))->assertRedirect('/admin/login');
    }

    private function manager(): User
    {
        $role = (new CreateRole)(null, 'Менеджер', [Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    public function test_the_manager_is_made_from_five_ticks_and_holds_exactly_them(): void
    {
        $this->actingAs($this->owner());

        Livewire::test(CreateRolePage::class)
            ->fillForm(['name' => 'Менеджер', 'powers' => ['clients', 'orders', 'rental', 'deposits', 'fleet']])
            ->call('create')
            ->assertHasNoFormErrors();

        $role = Role::query()->where('name', 'Менеджер')->firstOrFail();
        $this->assertFalse($role->is_builtin);
        $this->assertSame(['clients', 'deposits', 'fleet', 'orders', 'rental'], collect($role->powers())->map->value->sort()->values()->all());
        $this->assertMatchesRegularExpression('/^r[a-z0-9]{10}$/', $role->code, 'the code is made by the action');

        $this->assertStringContainsString(
            'Клієнти та їхні дані, Замовлення, Прокат, Застави, Парк одиниць',
            $this->text(Livewire::test(ListRoles::class)->html()),
        );
    }

    public function test_the_list_shows_names_powers_holders_and_never_the_code(): void
    {
        $this->actingAs($this->owner());
        $manager = $this->manager();
        $code = $manager->role;
        User::factory()->staff()->create(['role' => $code]);

        $page = Livewire::test(ListRoles::class)->assertCanSeeTableRecords(Role::all());
        $text = $this->text($page->html());

        foreach (['Усі повноваження', 'Менеджер', 'Вбудована', 'Клієнти та їхні дані, Замовлення, Прокат, Застави, Парк одиниць'] as $shown) {
            $this->assertStringContainsString($shown, $text);
        }
        $this->assertStringNotContainsString($code, $text, 'the key of a role is not shown to a person');
        $this->assertSame(2, (int) Role::query()->forListing()->whereKey($code)->firstOrFail()->holders_count);
    }

    private function queriesOnTheList(): int
    {
        DB::flushQueryLog();
        app(CurrentShopSetting::class)->forget(); // P-286: every measured request asks for the grid, as a request of its own does
        DB::enableQueryLog();
        $this->get(RoleResource::getUrl('index'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_list_costs_a_fixed_number_of_queries_however_many_roles(): void
    {
        $this->actingAs($this->owner());
        $this->assertSame(3, $this->queriesOnTheList(), 'three roles'); // P-286: the layout of every admin page asks for the grid (one narrow query)
        foreach (range(1, 12) as $i) {
            (new CreateRole)(null, "Роль {$i}", [Power::Orders, Power::Rental]);
        }

        $this->assertSame(3, $this->queriesOnTheList(), 'the page asks the database twice, the total of the roles and the roles with their holders and powers, 13 roles or 3, and the layout once for the grid (P-286)');
    }

    public function test_the_built_in_role_has_no_form_and_the_refusal_is_said_in_words(): void
    {
        $this->actingAs($this->owner());

        Livewire::test(EditRolePage::class, ['record' => 'full_access'])
            ->assertNotified('Не вдалося')
            ->assertRedirect(RoleResource::getUrl('index'));

        $this->get(RoleResource::getUrl('edit', ['record' => 'full_access']))->assertRedirect(RoleResource::getUrl('index'));
        $this->assertSame('Повний доступ', Role::findOrFail('full_access')->name);
        $this->assertSame(0, DB::table('role_powers')->where('role', 'full_access')->count());
    }

    public function test_the_refusal_of_the_built_in_role_reads_as_the_action_says_it(): void
    {
        $this->actingAs($this->owner());

        // Filament 5.12 (03.12) moved the notifications out of the response: the redirect carries a pointer to
        // the mailbox, and the browser fetches the words from there. So the claim - the person READS this
        // sentence, not a bare bounce back to the list - is made where the words now are.
        $this->followingRedirects()->get(RoleResource::getUrl('edit', ['record' => 'full_access']))->assertOk();

        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();
        $this->assertStringContainsString('Вбудовану роль повного доступу не редагують.', json_encode($mailbox->pull(), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_role_is_renamed_and_its_ticks_changed(): void
    {
        $this->actingAs($this->owner());
        $role = (new CreateRole)(null, 'Старе', [Power::Orders]);

        Livewire::test(EditRolePage::class, ['record' => $role->code])
            ->assertFormSet(['name' => 'Старе', 'powers' => ['orders']])
            ->fillForm(['name' => 'Нове', 'powers' => ['clients', 'setup']])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Нове', $role->fresh()->name);
        $this->assertSame(['clients', 'setup'], collect($role->fresh()->powers())->map->value->sort()->values()->all());
    }

    public function test_a_held_role_is_not_deleted_and_the_screen_says_why(): void
    {
        $this->actingAs($this->owner());
        $manager = $this->manager();

        Livewire::test(ListRoles::class)
            ->callTableAction('remove', Role::findOrFail($manager->role))
            ->assertNotified($this->refused('Роль, яку хтось має, не видаляють: спершу змініть роль цих користувачів.'));

        $this->assertTrue(Role::query()->whereKey($manager->role)->exists());

    }

    public function test_the_built_in_role_is_not_deleted(): void
    {
        $this->actingAs($this->owner());

        Livewire::test(ListRoles::class)
            ->callTableAction('remove', Role::findOrFail('full_access'))
            ->assertNotified('Не вдалося');

        $this->assertTrue(Role::query()->whereKey('full_access')->exists());
    }

    public function test_a_role_nobody_holds_is_deleted(): void
    {
        $this->actingAs($this->owner());
        $role = (new CreateRole)(null, 'Порожня', [Power::Orders]);

        Livewire::test(ListRoles::class)
            ->callTableAction('remove', $role)
            ->assertNotified('Роль видалено');

        $this->assertFalse(Role::query()->whereKey($role->code)->exists());
        $this->assertSame(0, DB::table('role_powers')->where('role', $role->code)->count());
    }

    public function test_a_change_that_leaves_nobody_with_full_access_is_undone_and_said(): void
    {
        // The only holder of full access holds it through a role made of all eight powers.
        $all = (new CreateRole)(null, 'Усе', Power::cases());
        $solo = User::factory()->create(['role' => $all->code]);
        $this->actingAs($solo);

        $this->assertTrue($solo->hasFullAccess());
        Livewire::test(EditRolePage::class, ['record' => $all->code])
            ->fillForm(['name' => 'Усе', 'powers' => ['clients']])
            ->call('save')
            ->assertNotified($this->refused('Останнього користувача з повним доступом не можна його позбавити: систему замкнуло б зсередини.'));

        $this->assertCount(8, $all->fresh()->powers(), 'the change was undone');
    }

    public function test_an_actor_who_lost_full_access_while_the_page_was_open_changes_nothing(): void
    {
        $lesser = (new CreateRole)(null, 'Скромна', [Power::Orders]);
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);

        $page = Livewire::test(EditRolePage::class, ['record' => $lesser->code]);
        // Between opening and saving the actor is given a lesser role. What is proved is the
        // consequence, whatever the framework does with the refused request: with APP_DEBUG on
        // Livewire throws (it has no snapshot to read in a 403 answer), with it off it does not.
        $user->role = $lesser->code;
        try {
            $page->fillForm(['name' => 'Скромна', 'powers' => Power::values()])->call('save');
        } catch (\InvalidArgumentException) {
            // The framework's way of reporting the refused request; not the proof.
        }

        $this->assertSame([Power::Orders], $lesser->fresh()->powers(), 'a lesser role changed a role');
        $this->assertSame('Скромна', $lesser->fresh()->name);
        $this->assertSame(1, DB::table('role_powers')->where('role', $lesser->code)->count());

        // Additional, and named as additional: WHICH of the two layers shut the path. Measured with
        // the screen's guard lifted (canAccess true): the data above stays unchanged anyway, because
        // UpdateRole refuses as well - but its refusal is SENT, as a notification by
        // RoleResource::refusal(). Shut by the screen's guard instead, handleRecordUpdate never runs
        // and nothing is sent. So silence here says the screen's guard did it, and the five
        // assertNotified() of this file are the same assertion in the positive.
        // The layer is named by that trace and not by a status: the 403 of the update request cannot
        // be read from a Livewire test, and the comment this replaced claimed it could.
        $page->assertNotNotified();
    }

    public function test_the_resource_decides_nothing_and_writes_nothing_itself(): void
    {
        $files = [
            app_path('Filament/Resources/Roles/RoleResource.php'),
            ...glob(app_path('Filament/Resources/Roles/Pages/*.php')),
        ];
        $code = implode("\n", array_map('file_get_contents', $files));

        foreach (['DB::', 'role_powers', '->save(', '->delete(', '->update(', '::create(', 'setPowers', 'hasFullAccess', 'Gate::', '->can('] as $needle) {
            $this->assertStringNotContainsString($needle, preg_replace('#/\*.*?\*/#s', '', $code), $needle);
        }
        foreach (['CreateRole', 'UpdateRole', 'DeleteRole'] as $action) {
            $this->assertStringContainsString("(new {$action})(auth()->user()", $code, $action.' is called with the real user as the actor');
        }
        $this->assertStringNotContainsString('(null,', $code);
    }
}
