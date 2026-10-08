<?php

namespace Tests\Feature\Rental\Filament;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-136 (docs/tasks/P-136-our-class-foreign-prefix.md): the `fi-*` namespace
 * belongs to Filament. A class WE invent there will one day meet a Filament
 * release and change meaning silently (the lesson of P-114, recorded in
 * docs/tasks/TEMPLATE.md and repeated by P-134 a few hours later, which is why
 * this is a test and not just a rule).
 *
 * The check is mechanical: every `fi-*` name in our templates, stylesheets and
 * PHP is looked up in `vendor/filament`. Present there means we are styling
 * Filament's class (`.fi-ta-cell`), which is fine. Absent means we made it up
 * under a foreign prefix. Our own classes carry `adm-` (admin-base.css).
 *
 * There is no allow-list of rules ("this prefix is fine"). What exists is a
 * CLOSED, shrink-only snapshot of the 115 names invented before this card
 * (own-classes-under-foreign-prefix.txt, the reason is in its header): a new
 * name is never added to it, and a name that left the code must leave the list
 * (test_the_debt_list_only_shrinks) so it cannot become permanent cover.
 * It runs with the whole suite (`artisan test`), so nobody has to remember it.
 */
class OwnClassPrefixTest extends TestCase
{
    private const DEBT = 'tests/Feature/Rental/Filament/own-classes-under-foreign-prefix.txt';

    private const NAME = '/(?<![A-Za-z0-9_-])fi-[a-z0-9][a-z0-9_-]*/';

    public function test_no_new_fi_class_is_invented(): void
    {
        $vendor = $this->vendorNames();

        $new = $this->invented($this->ourNames(), $vendor, $this->knownDebt());

        $this->assertSame([], $new, "Classes under Filament's `fi-` prefix that Filament does not have and that are not in the closed debt list. Rename them to `adm-`; do NOT add them to ".self::DEBT.":\n".implode("\n", $new));
    }

    public function test_the_debt_list_only_shrinks(): void
    {
        $ours = $this->ourNames();
        $gone = array_values(array_filter($this->knownDebt(), fn ($name) => ! isset($ours[$name])));

        $this->assertSame([], $gone, 'These names are in '.self::DEBT.' but no longer occur in our files; remove them from the list:'."\n".implode("\n", $gone));
    }

    public function test_a_name_filament_owns_cannot_sit_in_the_debt_list(): void
    {
        $vendor = $this->vendorNames();
        $wrong = array_values(array_filter($this->knownDebt(), fn ($name) => isset($vendor[$name])));

        $this->assertSame([], $wrong, 'These are Filament\'s own classes, not debt; remove them from '.self::DEBT);
    }

    public function test_an_invented_fi_class_is_found(): void
    {
        $dir = $this->scratch('.adm-fine { color: red; } .fi-made-up-by-us > .adm-x { color: blue; }', 'css');

        $found = $this->invented($this->namesIn([$dir], ['css']), ['fi-ta-cell' => true]);

        $this->assertSame(['fi-made-up-by-us  ('.$dir.'/probe.css)'], $found);
    }

    public function test_styling_a_real_filament_class_is_not_a_finding(): void
    {
        $dir = $this->scratch('.adm-row > .fi-ta-cell { opacity: .5; }', 'css');

        $this->assertSame([], $this->invented($this->namesIn([$dir], ['css']), ['fi-ta-cell' => true]));
    }

    /** @return array<string, string> name => first file */
    private function namesIn(array $roots, array $extensions): array
    {
        $names = [];
        $finder = (new Finder)->files()->in($roots)->ignoreVCS(true)->name(array_map(fn ($e) => "*.$e", $extensions));
        foreach ($finder as $file) {
            if (preg_match_all(self::NAME, $file->getContents(), $m)) {
                foreach ($m[0] as $name) {
                    $names[$name] ??= $file->getPathname();
                }
            }
        }

        return $names;
    }

    private function vendorNames(): array
    {
        $vendor = $this->namesIn([base_path('vendor/filament')], ['css', 'php', 'js', 'html']);
        $this->assertGreaterThan(500, count($vendor), 'vendor/filament scan found suspiciously few names');
        $this->assertArrayHasKey('fi-ta-cell', $vendor, 'sanity: Filament owns fi-ta-cell');

        return $vendor;
    }

    private function ourNames(): array
    {
        return $this->namesIn([base_path('resources'), base_path('app')], ['css', 'php', 'js']);
    }

    /** @return list<string> */
    private function knownDebt(): array
    {
        $lines = array_map('trim', file(base_path(self::DEBT)));

        return array_values(array_filter($lines, fn ($l) => $l !== '' && $l[0] !== '#'));
    }

    /** @return list<string> */
    private function invented(array $ours, array $vendor, array $debt = []): array
    {
        $out = [];
        foreach ($ours as $name => $file) {
            if (! isset($vendor[$name]) && ! in_array($name, $debt, true)) {
                $out[] = $name.'  ('.$file.')';
            }
        }

        return $out;
    }

    private function scratch(string $content, string $ext): string
    {
        $dir = sys_get_temp_dir().'/own-class-prefix-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/probe.$ext", $content);
        $this->beforeApplicationDestroyed(function () use ($dir, $ext) {
            @unlink("$dir/probe.$ext");
            @rmdir($dir);
        });

        return $dir;
    }
}
