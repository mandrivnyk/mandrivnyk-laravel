<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-325, ADR 0033: the storefront's look is one plain file, linked from the frame, built by nothing.
 * Four things are held here: the frame links exactly that file (on a real HTTP answer), the views
 * carry no style of their own and no build tooling, every class the views use has a rule in the
 * file (or is named below as a hook with no look), and the file stays inside the size at which
 * ADR 0033 says to reconsider.
 */
class StorefrontStylesheetTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const CSS = 'public/css/storefront.css';

    /**
     * Classes the views carry for tests, scripts or the next card, with no look of their own.
     *
     * P-584 added the footer's two columns: the grid above them places both (`2fr 1fr`, one column on a phone), so
     * neither needs a rule of its own - they are there to be NAMED, by the tests of the footer and by whoever has to
     * find the column of pages again.
     */
    private const HOOKS = ['attribute-value', 'value-text', 'home-categories--popular', 'home-categories--roots', 'home-collection', 'seo-kit', 'footer-pages', 'cart__sale-line', 'ct-info'];

    // P-629: `footer-contacts` left this list with the v3 kit - its stylesheet gives the column a rule of its own.

    public function test_the_frame_links_the_one_stylesheet_exactly_once(): void
    {
        $html = $this->get($this->at('/no-such-page/'))->assertNotFound()->getContent();

        $this->assertSame(1, preg_match_all('/<link rel="stylesheet" href="\/css\/storefront\.css\?v=\d+">/', $html));
        $this->assertSame(1, substr_count($html, 'rel="stylesheet"'));
        $this->assertFileExists(base_path(self::CSS));
        $this->assertStringContainsString('?v='.filemtime(base_path(self::CSS)).'"', $html);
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
        $css = (string) file_get_contents(base_path(self::CSS));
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

    public function test_the_file_stays_under_the_size_adr_0033_names(): void
    {
        $this->assertLessThan(2000, count(file(base_path(self::CSS))));
        $this->assertStringNotContainsString('@import', (string) file_get_contents(base_path(self::CSS)));
    }
}
