<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * P-673 (ADR 0041): OUR OWN admin strings are in `lang/admin/{uk,en,de}.json`, keyed by the Ukrainian
 * text, and the three files hold the same keys.
 *
 * The three rules this guards, in the order they would break:
 *   1. a label wrapped in `__()` whose key no file holds prints the key - the Ukrainian - on an
 *      English screen, and nothing goes red by itself;
 *   2. a NEW hardcoded label added later is invisible to `en` and `de` for ever, so the count of
 *      bare Cyrillic labels is a ratchet: it may fall, never rise;
 *   3. the keys of the three files must be the SAME SET, or a language silently shows another's text.
 *
 * What is deliberately NOT guarded here, and is named in the card instead: notification titles and
 * bodies, modal headings, helper texts and placeholders are still Ukrainian literals. This card took
 * the labels - the words on the navigation, the resources and the fields - which is what a person
 * reads first and what the owner's check names.
 */
class AdminStringsAreTranslatedTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const ROOTS = ['app/Filament', 'app/Modules'];

    public function test_the_three_files_hold_exactly_the_same_keys(): void
    {
        $uk = $this->file('uk');
        $en = $this->file('en');
        $de = $this->file('de');

        $this->assertNotEmpty($uk);
        $this->assertSame(array_keys($uk), array_keys($en), 'en is missing keys or has extra ones');
        $this->assertSame(array_keys($uk), array_keys($de), 'de is missing keys or has extra ones');
    }

    /**
     * Ukrainian is written down, not inferred: every key maps to itself, so the file IS the inventory.
     *
     * The one allowance is a trailing marker in square brackets, and it exists because Ukrainian spells
     * some singulars and plurals alike while English does not: «Замовлення» heads both the menu (orders)
     * and a column (the order this row belongs to), and one key cannot be both. The marker carries the
     * role, never reaches a screen, and the Ukrainian value is the bare word.
     */
    public function test_the_ukrainian_file_is_the_inventory_itself(): void
    {
        foreach ($this->file('uk') as $key => $value) {
            $this->assertSame(trim(preg_replace('/\s*\[[^\]]+\]$/u', '', $key)), $value, "«{$key}» is mapped to something else in uk.json");
        }
    }

    /** A translation that was left as the Ukrainian key is not a translation - it is a hole. */
    public function test_no_english_or_german_entry_is_still_ukrainian(): void
    {
        foreach (['en', 'de'] as $locale) {
            foreach ($this->file($locale) as $key => $value) {
                $this->assertNotSame($key, $value, "{$locale}.json: «{$key}» is still the Ukrainian text");
                $this->assertDoesNotMatchRegularExpression(
                    '/[\x{0430}-\x{044F}\x{0410}-\x{042F}\x{0456}\x{0406}\x{0457}\x{0407}\x{0454}\x{0404}\x{0491}\x{0490}]/u',
                    $value,
                    "{$locale}.json: «{$key}» still carries Cyrillic",
                );
            }
        }
    }

    /** Every key the code asks for exists. A `__('…')` with no entry prints its key on every screen. */
    public function test_every_key_the_admin_asks_for_is_in_the_files(): void
    {
        $known = array_keys($this->file('uk'));
        $asked = [];

        foreach ($this->adminFiles() as $path) {
            preg_match_all("/__\('([^']*[\x{0400}-\x{04FF}][^']*)'\)/u", (string) file_get_contents($path), $found);
            foreach ($found[1] as $key) {
                $asked[$key] = $path;
            }
        }

        $this->assertNotEmpty($asked);

        foreach ($asked as $key => $path) {
            $this->assertContains($key, $known, "«{$key}» is asked for in ".basename($path).' and is in no file');
        }
    }

    /**
     * The ratchet. 1 582 Cyrillic literals lived under `Filament` when this card started and 460 of
     * them were `->label(...)`; those are gone. The number left is the measured remainder (notifications,
     * modal texts, helper texts) and it may only go DOWN - a new hardcoded label pushes it up and turns
     * this red, which is the only moment anybody would notice.
     */
    public function test_no_label_is_a_bare_ukrainian_literal_any_more(): void
    {
        $bare = [];

        foreach ($this->adminFiles() as $path) {
            preg_match_all("/->label\('([^']*[\x{0400}-\x{04FF}][^']*)'\)/u", (string) file_get_contents($path), $found);
            foreach ($found[1] as $label) {
                $bare[] = basename($path).': '.$label;
            }
        }

        $this->assertSame([], $bare, 'these labels are hardcoded Ukrainian: '.implode(' | ', $bare));
    }

    /** And the static properties that held a label are gone with them - they cannot call `__()` at all. */
    public function test_no_static_property_holds_a_label(): void
    {
        $found = [];

        foreach ($this->adminFiles() as $path) {
            if (preg_match("/protected static [^=;]*\\\$(navigationGroup|navigationLabel|modelLabel|pluralModelLabel|title)\s*=\s*'[^']*[\x{0400}-\x{04FF}]/u", (string) file_get_contents($path))) {
                $found[] = basename($path);
            }
        }

        $this->assertSame([], $found, 'a label still sits in a static property: '.implode(', ', $found));
    }

    /** And the whole way through: the product list, in three languages, over HTTP. */
    public function test_the_product_list_names_itself_in_each_language(): void
    {
        $user = User::factory()->fullAccess()->create();

        foreach (['uk' => 'Товари', 'en' => 'Products', 'de' => 'Produkte'] as $locale => $word) {
            $user->forceFill(['locale' => $locale])->save();

            $html = $this->actingAs($user->fresh())->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();

            $this->assertStringContainsString($word, $html, "the list does not say «{$word}» in {$locale}");
        }
    }

    /** @return array<string, string> */
    private function file(string $locale): array
    {
        $path = base_path("lang/admin/{$locale}.json");
        $this->assertFileExists($path);

        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function adminFiles(): array
    {
        $found = [];

        foreach (self::ROOTS as $root) {
            /** @var \SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                $path = $file->getPathname();

                // Only the admin, and never an agent's worktree - those are whole copies of the repository.
                if ($file->isFile() && str_ends_with($path, '.php') && str_contains($path, '/Filament/') && ! str_contains($path, '/.claude/')) {
                    $found[] = $path;
                }
            }
        }

        return $found;
    }
}
