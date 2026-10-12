<?php

namespace Tests\Feature\Users;

use App\Access\Actions\CreateUser;
use App\Access\StartingPassword;
use App\Filament\Resources\Users\Pages\CreateUserPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-259 (reopened 2026-10-13): at least 12 characters, at most 72 BYTES, no demands on composition.
 * The ceiling is proved with Ukrainian letters (two bytes each): 36 letters are 72 bytes and pass,
 * 37 are 74 bytes and do not, though 37 characters is far under any character limit. Laravel's
 * `max:72` counts characters and would let 40 letters (80 bytes) through.
 */
class StartingPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->delete();
    }

    private function page(string $password, string $email = 'new@example.test')
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        return Livewire::test(CreateUserPage::class)
            ->fillForm(['name' => 'Олена', 'email' => $email, 'password' => $password])
            ->call('create');
    }

    public function test_eleven_characters_are_refused_and_the_refusal_names_the_minimum(): void
    {
        $page = $this->page('abcdefghijk');

        $page->assertHasFormErrors(['password']);
        $this->assertStringContainsString('щонайменше 12 символів', $page->errors()->first('data.password'));
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }

    public function test_twelve_lowercase_letters_are_accepted_no_composition_is_demanded(): void
    {
        $this->page('abcdefghijkl')->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', ['email' => 'new@example.test']);
    }

    public function test_the_floor_counts_characters_not_bytes(): void
    {
        $this->page(str_repeat('ї', 11))->assertHasFormErrors(['password']);
        $this->page(str_repeat('ї', 12), 'ok@example.test')->assertHasNoFormErrors();
    }

    public function test_thirty_six_ukrainian_letters_are_72_bytes_and_accepted(): void
    {
        $password = str_repeat('ї', 36);
        $this->assertSame(72, strlen($password));

        $this->page($password)->assertHasNoFormErrors();
        $this->assertDatabaseHas('users', ['email' => 'new@example.test']);
    }

    public function test_thirty_seven_ukrainian_letters_are_74_bytes_and_refused_naming_the_ceiling(): void
    {
        $password = str_repeat('ї', 37);
        $this->assertSame(37, mb_strlen($password));
        $this->assertSame(74, strlen($password));

        $page = $this->page($password);

        $page->assertHasFormErrors(['password']);
        $this->assertStringContainsString('не більше 72 байтів', $page->errors()->first('data.password'));
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }

    public function test_the_action_refuses_too_by_itself_so_the_form_is_not_the_only_door(): void
    {
        $owner = User::factory()->fullAccess()->create();

        try {
            (new CreateUser)($owner, 'Хтось', 'x@example.test', 'short');
            $this->fail('eleven or fewer characters must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString((string) StartingPassword::MIN_CHARACTERS, $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        (new CreateUser)($owner, 'Хтось', 'y@example.test', str_repeat('ї', 37));
    }

    public function test_the_action_accepts_the_edges(): void
    {
        $owner = User::factory()->fullAccess()->create();

        (new CreateUser)($owner, 'А', 'a@example.test', str_repeat('ї', 36));
        (new CreateUser)($owner, 'Б', 'b@example.test', 'abcdefghijkl');

        $this->assertDatabaseHas('users', ['email' => 'a@example.test']);
        $this->assertDatabaseHas('users', ['email' => 'b@example.test']);
    }
}
