<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-156: the two caveat paragraphs of the occupancy board are folded by default, the folded line
 * says in words what is folded, unfolding shows the same text, and the choice is remembered per
 * user in `users.board_notes_open`. The words themselves are P-102's decision ("the board must
 * not look complete"): the hashes below pin them byte for byte to the text as it stood before
 * the folding (taken from the blade at dc25e99, lines 21 and 26-30, one line per sentence group,
 * leading indentation removed). P-195 changed both texts on purpose (transit is on the board): the hashes were re-taken then.
 */
class BoardNotesTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_SHOWN_SHA1 = 'afeb5d84503c724d474183627741b8877361f2e7';

    /**
     * P-680: the sha of the paragraph with every run of whitespace squeezed to one space.
     *
     * It used to be the sha of the text line by line, and the translation broke it without losing a
     * word: the seven sentences were seven source lines and are now one `__()` key, so the text that
     * reaches the page is the same and its NEWLINES are not. The hash now says what the guard always
     * meant - this paragraph, word for word - and no longer pins where the Blade file wraps.
     *
     * Computed from the text as it stood before the translation (commit df862831), so a word lost in
     * the move still turns this red.
     */
    private const HOW_TO_READ_SHA1 = '9ef9563bee53a6a308344b6c668a20e092e1fd19';

    private const LABEL = 'Чого дошка не показує і як її читати';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->user = User::factory()->fullAccess()->create();
        $this->actingAs($this->user);
    }

    /** The text of the element with the given data-occ, as the lines it was written in. */
    private function textOf(string $html, string $occ): string
    {
        $this->assertSame(1, preg_match('/<div class="occ-notice" data-occ="'.$occ.'">(.*?)<\/div>/s', $html, $m), "no {$occ} on the page");
        $lines = array_filter(array_map('trim', explode("\n", html_entity_decode($m[1]))), fn ($l) => $l !== '');

        return implode("\n", $lines)."\n";
    }

    private function page(): string
    {
        return $this->get(OccupancyBoard::getUrl())->assertOk()->getContent();
    }

    public function test_the_board_opens_with_both_paragraphs_folded(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('data-occ="notes" data-open="0"', $html);
        $this->assertStringNotContainsString('data-occ="not-shown"', $html);
        $this->assertStringNotContainsString('data-occ="how-to-read"', $html);
        $this->assertStringNotContainsString('транзит Новою Поштою', $html);
        $this->assertStringNotContainsString('Дошка показує бронювання, стани одиниць', $html);
        $this->assertStringNotContainsString('Рахуються всі бронювання', $html);
    }

    public function test_the_folded_line_says_in_words_what_is_folded(): void
    {
        $html = $this->page();

        $this->assertSame(1, preg_match('/<button[^>]*data-occ="notes-toggle"[^>]*aria-expanded="false"[^>]*>(.*?)<\/button>/s', $html, $m));
        $text = preg_replace('/\s+/u', ' ', strip_tags($m[1]));
        $this->assertStringContainsString(self::LABEL, $text);
        $this->assertStringContainsString('Клітинка, що виглядає вільною, може бути недоступною.', $text);
        $this->assertStringContainsString('розгорнути', $text);
    }

    public function test_unfolding_shows_the_same_text_without_loss(): void
    {
        $this->user->forceFill(['board_notes_open' => true])->save();
        $html = $this->page();

        $this->assertStringContainsString('data-occ="notes" data-open="1"', $html);
        $this->assertSame(self::NOT_SHOWN_SHA1, sha1(OccupancyBoard::NOT_SHOWN));
        $this->assertSame(OccupancyBoard::NOT_SHOWN."\n", $this->textOf($html, 'not-shown'));
        $squeezed = trim((string) preg_replace('/\s+/u', ' ', $this->textOf($html, 'how-to-read')));
        $this->assertSame(self::HOW_TO_READ_SHA1, sha1($squeezed));
    }

    public function test_the_toggle_unfolds_and_folds_and_the_choice_is_remembered(): void
    {
        $this->assertFalse($this->user->fresh()->boardNotesOpen());

        Livewire::test(OccupancyBoard::class)
            ->assertDontSee(OccupancyBoard::NOT_SHOWN)
            ->call('toggleNotes')
            ->assertSee(OccupancyBoard::NOT_SHOWN);
        $this->assertTrue($this->user->fresh()->boardNotesOpen());

        // A later visit, a fresh request: still unfolded, nobody pressed anything.
        $this->assertStringContainsString('data-occ="notes" data-open="1"', $this->page());

        Livewire::test(OccupancyBoard::class)->call('toggleNotes')->assertDontSee(OccupancyBoard::NOT_SHOWN);
        $this->assertFalse($this->user->fresh()->boardNotesOpen());
        $this->assertStringContainsString('data-occ="notes" data-open="0"', $this->page());
    }

    public function test_the_choice_is_the_users_own(): void
    {
        $this->user->forceFill(['board_notes_open' => true])->save();
        $other = User::factory()->fullAccess()->create();

        $this->actingAs($other);
        $this->assertStringContainsString('data-occ="notes" data-open="0"', $this->page());
    }

    public function test_the_flag_is_not_mass_assignable(): void
    {
        $this->user->fill(['board_notes_open' => true])->save();

        $this->assertFalse($this->user->fresh()->boardNotesOpen());
    }

    public function test_the_other_warnings_stay_in_view_when_folded(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('data-occ="no-units"', $html, 'the empty-fleet warning is not one of the two folded paragraphs');
        $this->assertStringContainsString('data-occ="legend"', $html);
    }
}
