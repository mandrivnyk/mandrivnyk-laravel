<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Sites\StorefrontLook;
use Tests\TestCase;

/**
 * P-325, ADR 0033 and ADR 0034: the storefront's look is a SET of plain files, linked from the frame,
 * built by nothing. Four things are held here: the frame links exactly that set, in order, on a real HTTP
 * answer; the views carry no style of their own and no build tooling; every class the views use has a rule
 * somewhere in the set (or is named below as a hook with no look); and no file of the set reaches for a
 * build or an @import.
 *
 * P-657 replaced «one file under 2000 lines» with the set. ADR 0033's ceiling was a TRIGGER - «the
 * storefront has outgrown this decision» - and it fired: the file stood at 1999 of 2000 and the last card
 * to touch it packed its rules tighter than they read. ADR 0034 answers it with the set, and the measure
 * that replaces the number is the one this file can actually check: the look is plain files, nothing builds
 * them, and the frame links them in the one order the cascade allows. How many lines each of them holds is
 * a question for whoever reads them.
 */
class StorefrontStylesheetTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /**
     * Classes the views carry for tests, scripts or the next card, with no look of their own.
     *
     * P-584 added the footer's two columns: the grid above them places both (`2fr 1fr`, one column on a phone), so
     * neither needs a rule of its own - they are there to be NAMED, by the tests of the footer and by whoever has to
     * find the column of pages again.
     */
    private const HOOKS = ['attribute-value', 'value-text', 'home-categories--popular', 'home-categories--roots', 'home-collection', 'seo-kit', 'footer-pages', 'cart__sale-line', 'ct-info'];

    // P-629: `footer-contacts` left this list with the v3 kit - its stylesheet gives the column a rule of its own.

    public function test_the_frame_links_the_whole_set_in_the_cascades_order_and_nothing_else(): void
    {
        $html = $this->get($this->at('/no-such-page/'))->assertNotFound()->getContent();

        $this->assertSame(
            count(StorefrontLook::SHEETS),
            substr_count($html, 'rel="stylesheet"'),
            'the page links the set and no sheet beside it',
        );
        preg_match_all('/<link rel="stylesheet" href="\\/css\\/([a-z-]+\\.css)\\?v=(\\d+)">/', $html, $links);
        $this->assertSame(StorefrontLook::SHEETS, $links[1], 'the set, in the order the cascade needs');
        foreach (StorefrontLook::SHEETS as $index => $sheet) {
            $path = base_path('public/css/'.$sheet);
            $this->assertFileExists($path);
            $this->assertSame((string) filemtime($path), $links[2][$index], "{$sheet} is versioned by its own time");
        }
    }

    /**
     * P-657: the three frames of the storefront (app, solar, v3) link the set from ONE partial, so a file
     * added to it is added once. A layout that wrote the list out again would be the next card's 404.
     */
    public function test_every_frame_takes_the_set_from_the_one_partial(): void
    {
        foreach (['app', 'solar', 'v3'] as $layout) {
            $source = (string) file_get_contents(resource_path("views/sites/prokat/layouts/{$layout}.blade.php"));
            $this->assertStringContainsString("@include('sites.prokat.partials.stylesheets')", $source, $layout);
            $this->assertStringNotContainsString('rel="stylesheet"', $source, "{$layout} writes the list out itself");
        }
    }

    public function test_the_views_hold_no_style_of_their_own_and_no_build_tooling(): void
    {
        foreach ((new Finder)->files()->in(resource_path('views/sites/prokat'))->name('*.blade.php') as $file) {
            $source = $file->getContents();

            $this->assertStringNotContainsString('<style', $source, $file->getRelativePathname());
            $this->assertStringNotContainsString('@vite', $source, $file->getRelativePathname());
            $this->assertStringNotContainsString('npm', $source, $file->getRelativePathname());
            $this->assertStringNotContainsString(' style="', $source, $file->getRelativePathname());
        }
    }

    public function test_every_class_in_the_views_has_a_rule_or_is_a_named_hook(): void
    {
        $css = StorefrontLook::css();
        $used = [];
        foreach ((new Finder)->files()->in(resource_path('views/sites/prokat'))->name('*.blade.php') as $file) {
            preg_match_all('/class="([^"]*)"/', $file->getContents(), $attributes);
            foreach ($attributes[1] as $value) {
                foreach (preg_split('/\s+/', preg_replace('/\{\{.*?\}\}/s', ' ', $value)) as $token) {
                    // Only a literal class name: the word characters left after the template tags are cut out.
                    if (preg_match('/^[a-z][a-z0-9_-]*$/', $token)) {
                        $used[$token] = true;
                    }
                }
            }
            preg_match_all("/'\s(is-[a-z-]+)'/", $file->getContents(), $modifiers);
            foreach ($modifiers[1] as $modifier) {
                $used[$modifier] = true;
            }
        }

        $this->assertGreaterThan(40, count($used), 'the scan found the views');
        $missing = array_filter(array_keys($used), fn (string $class) => ! in_array($class, self::HOOKS, true)
            && preg_match('/\.'.preg_quote($class, '/').'(?![\w-])/', $css) !== 1);

        $this->assertSame([], array_values($missing), 'classes the views use that the stylesheet does not mention');
        foreach (self::HOOKS as $hook) {
            $this->assertSame(1, preg_match('/\.'.preg_quote($hook, '/').'(?![\w-])/', $css) === 1 ? 0 : 1, "{$hook} is named a hook but has a rule: take it off the list");
        }
    }

    /**
     * ADR 0034: the set is PLAIN files. No `@import` - that would make one file fetch another and take the
     * cascade out of the frame's hands - and nothing in them that needs a tool to run first.
     *
     * Read with the COMMENTS taken out, and that is not a detail: every file of the set explains in its own
     * head why there is no `@import` in it, and the first version of this test reddened on those words.
     */
    public function test_no_file_of_the_set_reaches_for_a_build(): void
    {
        foreach (StorefrontLook::SHEETS as $sheet) {
            $path = base_path('public/css/'.$sheet);
            $rules = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($path));
            $this->assertNotSame('', trim($rules), "{$sheet} holds no rule at all");
            foreach (['@import', '@vite', '@tailwind', '@apply', 'npm'] as $tool) {
                $this->assertStringNotContainsString($tool, $rules, "{$sheet}: {$tool}");
            }
        }
    }
}
