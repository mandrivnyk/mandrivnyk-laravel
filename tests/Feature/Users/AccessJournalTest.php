<?php

namespace Tests\Feature\Users;

use App\Access\AccessEvent;
use App\Access\AccessEventType;
use App\Access\AccessRefused;
use App\Access\Actions\AssignRole;
use App\Access\Actions\CreateRole;
use App\Access\Actions\DeleteRole;
use App\Access\Actions\RevokeAccess;
use App\Access\Actions\UpdateRole;
use App\Access\Power;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Role;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/**
 * P-272 / ADR 0013: the journal of access. Each of the five actions writes exactly ONE line, a
 * sentence in the owner's words (powers by label, never by code), with the actor, or "з оболонки
 * сервера" when the shell did it. The line is seen on the user and on the role, is never edited
 * or deleted, and costs the screens no extra query per line.
 */
class AccessJournalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        DB::table('users')->delete();
    }

    private function owner(): User
    {
        return User::factory()->fullAccess()->create(['name' => 'Артем Власник']);
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    }

    /** The words of the open window. Filament sends a modal as a partial, which `html()` of the test does not carry: the mounted action is asked for the content of its modal. */
    private function window(string $page, Role|User $record): string
    {
        $test = Livewire::test($page)->mountAction(TestAction::make('journal')->table($record));
        $test->assertActionMounted(TestAction::make('journal')->table($record));

        return $test->instance()->getMountedAction()->getModalContent()->render();
    }

    private function notes(): array
    {
        return AccessEvent::query()->orderBy('id')->pluck('note')->all();
    }

    public function test_creating_a_role_writes_one_line_with_the_powers_by_their_labels(): void
    {
        $owner = $this->owner();

        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients, Power::Orders, Power::Rental, Power::Deposits, Power::Fleet]);

        $line = AccessEvent::sole();
        $this->assertSame('Роль «Менеджер» створено: Клієнти та їхні дані, Замовлення, Прокат, Застави, Парк одиниць', $line->note);
        $this->assertSame([$owner->id, $role->code, null, AccessEventType::RoleCreated], [$line->actor_id, $line->role_code, $line->user_id, $line->type]);
        $this->assertNotNull($line->occurred_at);
    }

    public function test_changing_powers_writes_one_line_saying_what_was_added_and_taken_away(): void
    {
        $owner = $this->owner();
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients, Power::Setup]);

        (new UpdateRole)($owner, $role, 'Менеджер', [Power::Clients, Power::Catalogue]);

        $this->assertSame(2, AccessEvent::count());
        $this->assertSame('Роль «Менеджер»: додано «Каталог», прибрано «Наладка»', AccessEvent::query()->latest('id')->value('note'));
    }

    public function test_a_rename_without_new_powers_is_said_and_no_change_is_said_too(): void
    {
        $owner = $this->owner();
        $role = (new CreateRole)($owner, 'Старе', [Power::Clients]);

        (new UpdateRole)($owner, $role, 'Нове', [Power::Clients]);
        (new UpdateRole)($owner, $role->fresh(), 'Нове', [Power::Clients]);

        $this->assertSame(['Роль «Старе» створено: Клієнти та їхні дані', 'Роль «Нове»: перейменовано з «Старе»', 'Роль «Нове»: без змін'], $this->notes());
    }

    public function test_giving_and_taking_away_access_write_one_line_each_about_the_person(): void
    {
        $owner = $this->owner();
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients]);
        $person = User::factory()->create();

        (new AssignRole)($owner, $person, $role->code);
        $granted = AccessEvent::query()->where('type', 'granted')->sole();
        $this->assertSame('Доступ надано: роль «Менеджер»', $granted->note);
        $this->assertSame([$person->id, null], [$granted->user_id, $granted->role_code]);

        (new RevokeAccess)($owner, $person->fresh());
        $revoked = AccessEvent::query()->where('type', 'revoked')->sole();
        $this->assertSame('Доступ відкликано', $revoked->note);
        $this->assertSame($person->id, $revoked->user_id);
        $this->assertSame(3, AccessEvent::count());
    }

    public function test_taking_the_role_away_through_assign_is_the_same_sentence_as_revoking(): void
    {
        $owner = $this->owner();
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients]);
        $person = User::factory()->create(['role' => $role->code]);

        (new AssignRole)($owner, $person, null);

        $this->assertSame('Доступ відкликано', AccessEvent::query()->latest('id')->value('note'));
    }

    public function test_deleting_a_role_writes_one_line_that_outlives_the_role(): void
    {
        $owner = $this->owner();
        $role = (new CreateRole)($owner, 'Тимчасова', [Power::Clients]);

        (new DeleteRole)($owner, $role);

        $this->assertNull(Role::find($role->code));
        $this->assertSame('Роль «Тимчасова» видалено', AccessEvent::query()->latest('id')->value('note'));
        $this->assertSame(2, AccessEvent::count());
    }

    public function test_a_change_the_guard_undoes_leaves_no_line(): void
    {
        $owner = $this->owner();

        try {
            (new RevokeAccess)($owner, $owner);
            $this->fail('the last holder was let go');
        } catch (AccessRefused) {
        }

        $this->assertSame(0, AccessEvent::count());
    }

    public function test_the_shell_is_the_actor_null_and_the_screens_say_so_in_words(): void
    {
        $owner = $this->owner();
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients]);
        $person = User::factory()->create();

        (new AssignRole)(null, $person, $role->code);

        $line = AccessEvent::query()->where('type', 'granted')->sole();
        $this->assertNull($line->actor_id);

        $this->actingAs($owner);
        $body = $this->text($this->window(ListUsers::class, $person));
        $this->assertStringContainsString('з оболонки сервера Доступ надано: роль «Менеджер»', $body);
    }

    public function test_a_person_is_named_as_the_actor_and_no_power_code_reaches_the_page(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients, Power::Setup]);
        (new UpdateRole)($owner, $role, 'Менеджер', [Power::Clients, Power::Catalogue, Power::Development]);

        $body = $this->text($this->window(ListRoles::class, $role->fresh()));

        $this->assertStringContainsString('Артем Власник Роль «Менеджер»: додано «Каталог», «Розробка», прибрано «Наладка»', $body);
        $this->assertStringContainsString('Артем Власник Роль «Менеджер» створено: Клієнти та їхні дані, Наладка', $body);
        $this->assertStringNotContainsString('з оболонки сервера', $body);
        foreach ($this->journalText() as $note) {
            foreach (Power::values() as $code) {
                $this->assertDoesNotMatchRegularExpression('/\b'.$code.'\b/', $note);
            }
        }
    }

    /** @return list<string> */
    private function journalText(): array
    {
        return $this->notes();
    }

    public function test_an_empty_journal_reads_as_a_fact_not_as_an_error(): void
    {
        $this->actingAs($this->owner());

        foreach (['full_access', 'catalogue_only'] as $code) {
            $body = $this->text($this->window(ListRoles::class, Role::findOrFail($code)));
            $this->assertStringContainsString('Записів поки немає: до появи журналу зміни доступу ніде не записувалися, і задню історію ми не вигадуємо.', $body);
            $this->assertStringNotContainsString('Помилка', $body);
        }
        $this->assertSame(0, AccessEvent::count());
    }

    public function test_the_list_pages_open_over_http_with_the_journal_button(): void
    {
        $this->actingAs($this->owner());

        $this->get(RoleResource::getUrl('index'))->assertOk()->assertSee('Журнал');
        $this->get(UserResource::getUrl('index'))->assertOk()->assertSee('Журнал');
    }

    public function test_a_line_is_neither_edited_nor_deleted(): void
    {
        (new CreateRole)($this->owner(), 'Менеджер', [Power::Clients]);
        $line = AccessEvent::sole();

        try {
            $line->update(['note' => 'інакше']);
            $this->fail('a line was edited');
        } catch (LogicException) {
        }
        try {
            $line->delete();
            $this->fail('a line was deleted');
        } catch (LogicException) {
        }

        $this->assertSame('Роль «Менеджер» створено: Клієнти та їхні дані', AccessEvent::sole()->note);
    }

    public function test_the_window_costs_the_same_queries_for_one_line_and_for_forty(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients]);
        $count = function () use ($role): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->window(ListRoles::class, $role);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count();
        $one = $count();
        for ($i = 0; $i < 40; $i++) {
            (new UpdateRole)($owner, $role->fresh(), 'Менеджер', $i % 2 ? [Power::Clients] : [Power::Orders]);
        }
        $many = $count();

        fwrite(STDERR, "\nP-272 queries (journal window): one line={$one} forty-one lines={$many}\n");
        $this->assertSame($one, $many);
    }

    public function test_the_lists_cost_the_same_queries_with_and_without_lines(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $count = function (string $page): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test($page)->html();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count(ListRoles::class);
        $roles = $count(ListRoles::class);
        $users = $count(ListUsers::class);
        $role = (new CreateRole)($owner, 'Менеджер', [Power::Clients]);
        $role2 = (new CreateRole)($owner, 'Інша', [Power::Orders]);
        for ($i = 0; $i < 20; $i++) {
            (new UpdateRole)($owner, $role->fresh(), 'Менеджер', $i % 2 ? [Power::Clients] : [Power::Orders]);
            (new AssignRole)($owner, User::factory()->create(), $role2->code);
        }
        // the extra roles and users add rows; compare against a table of the same size with no lines
        $withLines = [$count(ListRoles::class), $count(ListUsers::class)];
        DB::table('access_events')->delete();
        $noLines = [$count(ListRoles::class), $count(ListUsers::class)];

        fwrite(STDERR, "\nP-272 queries (lists): roles empty-db={$roles} with-lines={$withLines[0]} no-lines={$noLines[0]}; users empty-db={$users} with-lines={$withLines[1]} no-lines={$noLines[1]}\n");
        $this->assertSame($noLines, $withLines);
    }
}
