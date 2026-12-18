<?php

namespace Tests\Unit;

use App\Http\Middleware\SetAdminLocale;
use App\Modules\Rental\Catalogue\LanguageReadiness;
use App\Modules\Sites\Support\ContentLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * P-671 (ADR 0041): the languages are declared in `config/locales.php` and nowhere else.
 *
 * The card changes no behaviour, so most of what is below is a statement about WHERE a fact
 * lives rather than what it is. The two subset rules are the load-bearing ones: they let the
 * declared set run ahead of the served set - which is the whole point of declaring `de` and
 * `en` before P-676 serves them - without letting the served set run ahead of the declaration.
 */
class LocaleSetsTest extends TestCase
{
    public function test_the_sets_are_the_ones_the_decision_declares(): void
    {
        $this->assertSame(['uk', 'ru', 'de', 'en'], config('locales.content'), 'content: ADR 0041');
        $this->assertSame(['uk', 'en', 'de'], config('locales.admin'), 'the panel: ADR 0041 revises P-97');
        $this->assertSame('uk', config('locales.default'));
    }

    public function test_the_default_belongs_to_both_sets(): void
    {
        $this->assertContains(config('locales.default'), config('locales.content'));
        $this->assertContains(config('locales.default'), config('locales.admin'));
    }

    /**
     * The storefront may serve FEWER languages than are declared, never more: `routes/prokat.php`
     * publishes a copy of every route per entry of `sites.locales`, so an entry there is a live
     * address. Today it is uk and ru; P-676 adds de and en, and this rule is what keeps that card
     * from publishing a language the content set does not know.
     */
    public function test_the_storefront_serves_a_subset_of_the_declared_languages(): void
    {
        $served = array_keys((array) config('sites.locales'));

        // P-676 added de and en. The subset rule is the part that matters and it still holds: a
        // prefix for a language nobody declared cannot appear.
        $this->assertSame(['uk', 'ru', 'de', 'en'], $served);
        $this->assertSame([], array_diff($served, (array) config('locales.content')));

        // And the two that borrow are served, declared, and not the default - the three things
        // `ContentLocale::borrows()` relies on.
        $borrowing = (array) config('locales.borrow_default');
        $this->assertSame(['de', 'en'], $borrowing);
        $this->assertSame([], array_diff($borrowing, $served));
        $this->assertNotContains((string) config('locales.default'), $borrowing);
    }

    /**
     * P-675 widened this and split it in two: the queue COUNTS every declared language, while the
     * guard that refuses a nameless record watches a smaller set.
     *
     * The split is the load-bearing part. A guard over a language nobody has written yet is red on
     * every record from the day the language is declared, and a guard that cannot be got to green
     * stops being read - whereas a count of what is missing is exactly what the screen is for.
     *
     * P-676 is why the guarded set is «with pages of their own» and not «served»: de and en are
     * served now, and for one commit this read the served set - which would have failed the guard
     * on all 151 products. A borrowing language shows the default language's name, so it cannot be
     * nameless; there is nothing there for a guard to find.
     */
    public function test_the_translation_queue_counts_every_language_and_guards_the_ones_with_their_own_pages(): void
    {
        $this->assertSame((array) config('locales.content'), LanguageReadiness::locales());
        $this->assertSame(ContentLocale::withOwnPages(), LanguageReadiness::guardLocales());
        $this->assertSame([], array_diff(LanguageReadiness::guardLocales(), LanguageReadiness::locales()));
        $this->assertNotContains('de', LanguageReadiness::guardLocales(), 'served, counted, and not guarded');
    }

    /** The panel pins the declared default on every request - the same Ukrainian P-97 pinned. */
    public function test_the_panel_pins_the_declared_default(): void
    {
        App::setLocale('en');

        $response = (new SetAdminLocale)->handle(Request::create('/admin'), function () {
            $this->assertSame(config('locales.default'), App::getLocale(), 'inside the request');

            return response('ok');
        });

        $this->assertSame('ok', $response->getContent());
    }

    /**
     * No second spelling of the default. `config/sites.php` held one until this card, and two
     * sources is the state this card exists to end - the drift it would allow is silent.
     */
    #[DataProvider('searchedDirectories')]
    public function test_nothing_spells_the_default_language_outside_the_one_config(string $directory): void
    {
        foreach (self::phpFilesIn($directory) as $path) {
            $this->assertStringNotContainsString(
                // Spelled in halves so that this file is not its own first finding.
                'sites.'.'default_locale',
                (string) file_get_contents($path),
                basename($path).' still reads the default from config/sites.php',
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function searchedDirectories(): array
    {
        return ['app' => ['app'], 'config' => ['config'], 'routes' => ['routes'], 'views' => ['resources/views'], 'tests' => ['tests']];
    }

    /** @return list<string> */
    private static function phpFilesIn(string $directory): array
    {
        $root = base_path($directory);
        $found = [];

        /** @var \SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            // The agents' worktrees are whole copies of the repository: counting them counts the same file twice.
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php') || str_contains($file->getPathname(), '/.claude/')) {
                continue;
            }

            $found[] = $file->getPathname();
        }

        return $found;
    }
}
