<?php

namespace Tests\Feature\Users;

use App\Access\AccessRefused;
use App\Access\Actions\CreateRole;
use App\Access\Actions\CreateUser;
use App\Access\Power;
use App\Access\PowerLayout;
use App\Filament\Resources\Users\Pages\CreateUserPage;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Modules\Rental\Models\CurrentShopSetting;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-259 / ADR 0031 items 7-8: the users screen. The rules are the actions' (AccessGuardsTest); these
 * tests prove the screen CALLS them with the real user, puts their refusals into words, and handles
 * the starting password the owner writes (hashed, not logged, not echoed back, not a pass by itself).
 */
class UsersScreenTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple 7731';

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        // The guard counts every holder of full access in the table.
        DB::table('users')->delete();
    }

    private function owner(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function manager(): User
    {
        $role = (new CreateRole)(null, 'Менеджер', [Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]);

        return User::factory()->staff()->create(['role' => $role->code]);
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    private function refused(string $words): Notification
    {
        return Notification::make()->danger()->title('Не вдалося')->body($words)->persistent();
    }

    private function panel(): Panel
    {
        return filament()->getPanel('admin');
    }

    // ---- place in the layout and access ----

    public function test_the_screen_is_one_of_two_that_only_full_access_opens_and_no_power_owns_it(): void
    {
        $this->assertCount(8, PowerLayout::homes());
        $this->assertContains(UserResource::class, PowerLayout::fullAccessOnly());
        $this->assertNull(PowerLayout::homeOf(UserResource::class));
        $this->assertTrue(PowerLayout::opensForFullAccess($this->owner(), UserResource::class));
        $this->assertFalse(PowerLayout::opensForFullAccess($this->manager(), UserResource::class));
    }

    public function test_full_access_opens_the_screen_by_address_and_sees_it_in_the_menu(): void
    {
        $this->actingAs($this->owner());

        $this->get(UserResource::getUrl('index'))->assertOk()->assertSee('Користувачі');
        $this->get(UserResource::getUrl('create'))->assertOk()->assertSee('Початковий пароль');
        $menu = collect(filament()->getNavigation())->mapWithKeys(fn ($g) => [(string) $g->getLabel() => collect($g->getItems())->map->getLabel()->all()]);
        $this->assertContains('Користувачі', $menu['Наладка']);
    }

    public function test_the_manager_neither_sees_nor_opens_it(): void
    {
        $this->actingAs($this->manager());

        $this->get('/admin')->assertOk()->assertDontSee('/admin/users');
        $this->get(UserResource::getUrl('index'))->assertForbidden();
        $this->get(UserResource::getUrl('create'))->assertForbidden();
    }

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $this->get(UserResource::getUrl('index'))->assertRedirect('/admin/login');
    }

    // ---- the list ----

    public function test_the_list_shows_name_email_role_name_and_whether_the_person_is_inside(): void
    {
        $owner = $this->owner();
        $manager = $this->manager();
        $empty = (new CreateRole)(null, 'Порожня', []);
        $emptyUser = User::factory()->create(['role' => $empty->code]);
        $none = User::factory()->create();
        $this->actingAs($owner);

        $page = Livewire::test(ListUsers::class)->assertCanSeeTableRecords(User::all());
        $text = $this->text($page->html());

        foreach ([$owner->email, $manager->email, 'Повний доступ', 'Менеджер', 'Порожня', 'Без ролі'] as $shown) {
            $this->assertStringContainsString($shown, $text);
        }
        $this->assertStringNotContainsString($manager->role, $text, 'the code of a role is not shown');
        $page->assertTableColumnFormattedStateSet('in_panel', 'Так', $owner)
            ->assertTableColumnFormattedStateSet('in_panel', 'Так', $manager)
            ->assertTableColumnFormattedStateSet('in_panel', 'Ні', $emptyUser)
            ->assertTableColumnFormattedStateSet('in_panel', 'Ні', $none)
            ->assertTableColumnStateSet('role_name', 'Менеджер', $manager);
        $this->assertFalse($emptyUser->canAccessPanel($this->panel()), 'the column agrees with the pass of P-249');
    }

    public function test_the_list_says_that_people_are_revoked_not_deleted_and_has_no_delete(): void
    {
        $this->actingAs($this->owner());
        $this->manager();

        $page = Livewire::test(ListUsers::class);
        $text = $this->text($page->html());

        $this->assertStringContainsString('Користувачів не видаляють: вони записані авторами у журналах. Доступ відкликають', $text);
        $page->assertTableActionExists('revoke')->assertTableActionDoesNotExist('delete')->assertTableActionDoesNotExist('remove');
        $this->assertStringNotContainsString('Видалити', $text);
        $page->assertTableBulkActionDoesNotExist('delete');
    }

    private function queriesOnTheList(): int
    {
        DB::flushQueryLog();
        app(CurrentShopSetting::class)->forget(); // P-286: every measured request asks for the grid, as a request of its own does
        DB::enableQueryLog();
        $this->get(UserResource::getUrl('index'))->assertOk()->assertSee('Користувачі');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_list_costs_a_fixed_number_of_queries_however_many_people(): void
    {
        $this->actingAs($this->owner());
        $first = $this->queriesOnTheList();
        $role = (new CreateRole)(null, 'Ще', [Power::Orders]);
        User::factory()->count(15)->create(['role' => $role->code]);

        $this->assertSame($first, $this->queriesOnTheList(), '16 people more, the same number of queries');
        $this->assertSame(3, $first, 'measured: the page asks the database twice, however many people, and the layout once for the grid (P-286)');
    }

    // ---- creating ----

    public function test_creating_makes_a_user_without_a_role_and_that_user_does_not_enter_the_panel(): void
    {
        $this->actingAs($this->owner());

        Livewire::test(CreateUserPage::class)
            ->fillForm(['name' => 'Олена', 'email' => 'olena@example.test', 'password' => self::PASSWORD])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::query()->where('email', 'olena@example.test')->firstOrFail();
        $this->assertNull($user->role);
        $this->assertFalse($user->canAccessPanel($this->panel()), 'P-249: no role, no entry');
    }

    public function test_the_role_is_the_second_step_and_the_action_alone_gives_none(): void
    {
        $owner = $this->owner();
        $made = (new CreateUser)($owner, 'Іван', 'ivan@example.test', self::PASSWORD);
        $this->assertNull($made->fresh()->role);
        $this->assertFalse($made->fresh()->canAccessPanel($this->panel()));

        $this->actingAs($owner);
        Livewire::test(CreateUserPage::class)
            ->fillForm(['name' => 'Марія', 'email' => 'maria@example.test', 'password' => self::PASSWORD, 'role' => 'catalogue_only'])
            ->call('create')
            ->assertHasNoFormErrors();
        $maria = User::query()->where('email', 'maria@example.test')->firstOrFail();
        $this->assertSame('catalogue_only', $maria->role);
        $this->assertTrue($maria->canAccessPanel($this->panel()));
    }

    public function test_a_lesser_actor_creates_nobody(): void
    {
        $this->expectException(AuthorizationException::class);
        (new CreateUser)($this->manager(), 'Хтось', 'x@example.test', self::PASSWORD);
    }

    public function test_the_password_is_hashed_and_the_person_can_enter_with_it(): void
    {
        $this->actingAs($this->owner());

        Livewire::test(CreateUserPage::class)
            ->fillForm(['name' => 'Олена', 'email' => 'olena@example.test', 'password' => self::PASSWORD, 'role' => 'catalogue_only'])
            ->call('create');

        $stored = (string) DB::table('users')->where('email', 'olena@example.test')->value('password');
        $this->assertNotSame(self::PASSWORD, $stored);
        $this->assertStringNotContainsString(self::PASSWORD, $stored);
        $this->assertTrue(Hash::isHashed($stored));
        $this->assertTrue(Hash::check(self::PASSWORD, $stored));

        auth()->logout();
        $this->post('/admin/login', []); // the login form is Livewire; the credential check is what matters:
        $this->assertTrue(auth()->guard('web')->validate(['email' => 'olena@example.test', 'password' => self::PASSWORD]));
        $this->assertFalse(auth()->guard('web')->validate(['email' => 'olena@example.test', 'password' => 'wrong']));
    }

    public function test_the_password_is_not_echoed_back_into_the_page(): void
    {
        $this->actingAs($this->owner());

        $page = Livewire::test(CreateUserPage::class)
            ->fillForm(['name' => 'Олена', 'email' => 'olena@example.test', 'password' => self::PASSWORD]);

        $this->assertStringNotContainsString(self::PASSWORD, $page->html(), 'no value attribute carries it');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="password"[^>]*\svalue=/', $page->html());
        $this->assertSame('password', $this->passwordInputType($page->html()));
    }

    private function passwordInputType(string $html): ?string
    {
        return preg_match('/<input[^>]*type="(password)"/', $html, $m) ? $m[1] : null;
    }

    public function test_after_a_failed_attempt_the_password_is_not_sent_back_in_the_state(): void
    {
        $this->actingAs($this->owner());
        User::factory()->create(['email' => 'taken@example.test']);

        $page = Livewire::test(CreateUserPage::class)
            ->fillForm(['name' => 'Олена', 'email' => 'taken@example.test', 'password' => self::PASSWORD])
            ->call('create')
            ->assertHasFormErrors(['email']);

        $this->assertNull($page->get('data.password'));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($page->snapshot));
        $this->assertStringNotContainsString(self::PASSWORD, $page->html());
        $this->assertSame('taken@example.test', $page->get('data.email'), 'the rest of the form stays');
    }

    public function test_the_password_stays_out_of_the_log_even_when_the_creation_blows_up(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'p259log');
        config([
            'logging.default' => 'p259',
            'logging.channels.p259' => ['driver' => 'single', 'path' => $file, 'level' => 'debug'],
        ]);
        Log::forgetChannel('p259');
        $this->actingAs($this->owner());
        User::creating(fn () => throw new \RuntimeException('boom inside the creation'));
        // Production may hide the arguments of a trace; a developer's machine prints them. The check must hold in the worse case.
        $before = ini_set('zend.exception_ignore_args', '0');

        try {
            Livewire::test(CreateUserPage::class)
                ->fillForm(['name' => 'Олена', 'email' => 'olena@example.test', 'password' => self::PASSWORD])
                ->call('create');
            $this->fail('the creation did not blow up');
        } catch (\RuntimeException $e) {
            report($e);
            $ours = array_filter($e->getTrace(), fn (array $frame) => in_array($frame['class'] ?? '', [CreateUser::class, CreateUserPage::class], true) && in_array($frame['function'], ['__invoke', 'handleRecordCreation'], true));
        } finally {
            ini_set('zend.exception_ignore_args', $before);
            User::flushEventListeners();
        }

        $this->assertCount(2, $ours, 'the two frames that hold the password are in the trace, so the check looks at something');
        foreach ($ours as $frame) {
            $this->assertStringNotContainsString(self::PASSWORD, var_export($frame['args'], true), $frame['function'].' hands tools that print arguments a sealed value, not the password');
        }

        $log = (string) file_get_contents($file);
        @unlink($file);
        $this->assertStringContainsString('boom inside the creation', $log, 'the exception was logged, so the check looks at something');
        $this->assertStringContainsString('CreateUser->__invoke', $log, 'the trace passes through the action that holds the password');
        $this->assertStringNotContainsString(self::PASSWORD, $log);
        $this->assertStringNotContainsString(substr(self::PASSWORD, 0, 15), $log, 'PHP prints the first 15 characters of a string argument');
    }

    // ---- giving, changing, revoking ----

    public function test_a_role_is_given_and_changed_through_the_action_with_the_real_actor(): void
    {
        $owner = $this->owner();
        $person = User::factory()->create();
        $this->actingAs($owner);

        Livewire::test(ListUsers::class)
            ->callTableAction('changeRole', $person, ['role' => 'catalogue_only'])
            ->assertNotified('Роль змінено');
        $this->assertSame('catalogue_only', $person->fresh()->role);

        Livewire::test(ListUsers::class)
            ->callTableAction('changeRole', $person, ['role' => 'full_access'])
            ->assertNotified('Роль змінено');
        $this->assertSame('full_access', $person->fresh()->role);
    }

    public function test_revoking_keeps_the_row_empties_the_role_and_shuts_the_panel(): void
    {
        $this->actingAs($this->owner());
        $manager = $this->manager();
        $this->assertTrue($manager->canAccessPanel($this->panel()));

        Livewire::test(ListUsers::class)
            ->callTableAction('revoke', $manager)
            ->assertNotified('Доступ відкликано');

        $this->assertTrue(User::query()->whereKey($manager->id)->exists(), 'the row stays');
        $this->assertNull($manager->fresh()->role, 'the role is empty');
        $this->assertFalse($manager->fresh()->canAccessPanel($this->panel()), 'the panel does not let in');
        Livewire::test(ListUsers::class)->assertCanSeeTableRecords(User::all());
    }

    public function test_the_revoke_button_is_there_only_for_a_person_who_has_a_role(): void
    {
        $this->actingAs($this->owner());
        $manager = $this->manager();
        $none = User::factory()->create();

        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('revoke', $manager)
            ->assertTableActionHidden('revoke', $none);
    }

    public function test_the_last_holder_cannot_revoke_themselves_and_the_screen_says_why(): void
    {
        $only = $this->owner();
        $this->actingAs($only);

        Livewire::test(ListUsers::class)
            ->callTableAction('revoke', $only)
            ->assertNotified($this->refused('Останнього користувача з повним доступом не можна його позбавити: систему замкнуло б зсередини.'));

        $this->assertSame('full_access', $only->fresh()->role);
    }

    public function test_the_last_holder_cannot_give_themselves_a_lesser_role_and_the_screen_says_why(): void
    {
        $only = $this->owner();
        $this->actingAs($only);

        Livewire::test(ListUsers::class)
            ->callTableAction('changeRole', $only, ['role' => 'catalogue_only'])
            ->assertNotified($this->refused('Останнього користувача з повним доступом не можна його позбавити: систему замкнуло б зсередини.'));

        $this->assertSame('full_access', $only->fresh()->role);
    }

    public function test_with_two_holders_one_may_be_revoked_by_the_other_and_then_the_last_is_held(): void
    {
        $first = $this->owner();
        $second = $this->owner();
        $this->actingAs($first);

        Livewire::test(ListUsers::class)->callTableAction('revoke', $second)->assertNotified('Доступ відкликано');
        $this->assertNull($second->fresh()->role);

        Livewire::test(ListUsers::class)
            ->callTableAction('revoke', $first)
            ->assertNotified($this->refused('Останнього користувача з повним доступом не можна його позбавити: систему замкнуло б зсередини.'));
        $this->assertSame('full_access', $first->fresh()->role);
    }

    public function test_an_actor_who_lost_full_access_while_the_page_was_open_changes_nothing(): void
    {
        $user = $this->owner();
        $victim = $this->manager();
        $this->actingAs($user);

        $page = Livewire::test(ListUsers::class);
        $user->role = 'catalogue_only';
        $user->save();
        try {
            $page->callTableAction('revoke', $victim);
        } catch (\Throwable) {
            // shut to them before any action runs
        }

        $this->assertNotNull($victim->fresh()->role);
    }

    public function test_the_model_still_refuses_deletion_and_the_screen_offers_none(): void
    {
        $user = User::factory()->create();

        try {
            $user->delete();
            $this->fail('a user was deleted');
        } catch (AccessRefused $e) {
            $this->assertSame('Користувача не видаляють: він записаний автором у журналах. Доступ відкликають.', $e->getMessage());
        }
        $this->assertTrue(User::query()->whereKey($user->id)->exists());
    }

    // ---- the resource decides nothing ----

    public function test_there_are_no_view_preferences_on_the_screen(): void
    {
        $this->actingAs($this->owner());
        $code = file_get_contents(app_path('Filament/Resources/Users/UserResource.php'))
            .implode('', array_map('file_get_contents', glob(app_path('Filament/Resources/Users/Pages/*.php'))));

        foreach (['order_card_width', 'order_card_blocks', 'board_notes_open', 'orders_list_width'] as $preference) {
            $this->assertStringNotContainsString($preference, $code);
        }
        $page = Livewire::test(CreateUserPage::class);
        $names = array_keys($page->instance()->form->getFlatFields());
        $this->assertEqualsCanonicalizing(['name', 'email', 'role', 'password'], $names);
    }

    public function test_the_resource_decides_nothing_and_writes_nothing_itself(): void
    {
        $files = [
            app_path('Filament/Resources/Users/UserResource.php'),
            ...glob(app_path('Filament/Resources/Users/Pages/*.php')),
        ];
        $code = preg_replace('#/\*.*?\*/#s', '', implode("\n", array_map('file_get_contents', $files)));
        $code = str_replace('parent::create(', 'parent::made(', $code);

        foreach (['DB::', '->save(', '->delete(', '->update(', '::create(', 'new User', 'Gate::', '->can(', 'hasFullAccess', '->role =', 'Hash::', 'bcrypt('] as $needle) {
            $this->assertStringNotContainsString($needle, $code, $needle);
        }
        foreach (['AssignRole', 'RevokeAccess', 'CreateUser'] as $action) {
            $this->assertStringContainsString("(new {$action})(auth()->user()", $code, $action.' is called with the real user as the actor');
        }
        $this->assertStringNotContainsString('(null,', $code);
        $this->assertStringNotContainsString('DeleteAction', $code);
        $this->assertStringNotContainsString('Видалити', $code);
    }
}
