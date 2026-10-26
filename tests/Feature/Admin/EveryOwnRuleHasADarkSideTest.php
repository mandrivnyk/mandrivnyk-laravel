<?php

namespace Tests\Feature\Admin;

use PHPUnit\Framework\TestCase;

/**
 * docs/tasks/P-298-the-board-has-no-dark-theme-at-all.md: a rule of OUR stylesheets that paints a colour has a dark side.
 *
 * Why it exists. The occupancy board had no dark theme at all: 412 captions at 1.00 to 1.27:1 (white on white), and
 * the status pill of an order the same, because Filament's `--gray-50` is near white in BOTH themes, so a rule that
 * reads `var(--gray-50)` or `#fff` is a light-theme rule. Nothing failed: a stylesheet that paints is not wrong in any
 * way a test of its text can see. This guard is the one place that reads the paint.
 *
 * What it reads: every rule of every file below resources/css/filament that sets `color`, `background` or
 * `background-color`, split by selector (a list is several rules). A rule is accepted when
 *   - its whole value is a keyword (inherit, transparent, ...) or one `var(--x)` of a variable written ONCE PER THEME,
 *     i.e. defined both in a `:root` block and in a `.dark` block (the way `--adm-row-hover` is, P-288, and the
 *     `--occ-*` of the board); or
 *   - a rule `.dark <the same selector>` exists and declares a colour, a background or a custom property (a pastel
 *     strip that keeps its ground in both themes has its INK turned in the dark: that is its dark side); or
 *   - it is named in EXEMPT with the reason, and the exemption is alive (it must match a rule that would fail
 *     without it).
 *
 * Scope, in numbers (measured 2026-10-16 on HEAD before the card, by this very reader): 181 selector-rules paint a
 * colour in 15 files, and 75 of them had no dark side: the board 28, the order card 16, the other five files 31.
 * Fully covered: the two files the card repaired (the board 0, the order card 4 exemptions with reasons). The five
 * others are PENDING, each with the number of rules still without a dark side pinned (31 together): the number may
 * only fall (a rule added there fails), and a new file is in neither list and fails. That is a narrowing with a
 * name, not a pass: those rules are not proven readable, they are only not allowed to multiply.
 *
 * NOT PROVEN here: that a dark side is readable. A rule can have a `.dark` twin and still be 1.3:1. Readability was
 * measured in Chromium (text colour against the real ground through every transparent layer, WCAG ratio); the
 * numbers are in the report of the card. This file stops the hole from being dug again, it does not measure it.
 * Not covered either: borders and outlines (the card is about colour of text and ground), and the rules inside
 * `@media`/`@keyframes` blocks (the parser skips what starts with `@`, as the guard of P-284 does).
 */
class EveryOwnRuleHasADarkSideTest extends TestCase
{
    private const PAINT = '/(?:^|;)\s*(color|background|background-color)\s*:\s*([^;]+)/';

    /** Files that are clean: no rule without a dark side, but the exemptions below. */
    private const COVERED = [
        'css/filament/rental/occupancy-board.css',
        // P-502, the contents of a long page of the group 'Проєкт': every rule that sets a colour has its dark
        // side beside it, and every colour is a variable of the panel. It is a nav of links over a card background,
        // the same pair the panel uses for its own cards, so nothing new was invented to look at.
        'css/filament/toc.css',
        'css/filament/orders/order-card.css',
        // P-301, the screen of the attributes: written after this guard, with every colour a variable of its own
        // written once per theme. Measured on the page in Chromium: nothing below 4.5:1 in either theme.
        'css/filament/rental/catalogue-attributes.css',
        // P-354, the state of the Nova Poshta directory: every colour a variable of its own per theme. NOT measured in a
        // browser: the ratios were COMPUTED from the declared colours (WCAG relative luminance, Filament's own palette,
        // 2026-10-18) and nobody has looked at the rendered page. Text pairs, light / dark (on gray-900, on gray-950):
        // ok 8.67 / 10.74, 12.61; warning 8.17 / 10.45, 12.34; muted text 7.73 on white, 7.40 on gray-50 / 6.74, 7.56.
        // The warning's border (warning-500 on warning-100) is 1.93:1 - a non-text edge, below 3:1; the words carry the
        // meaning. Not covered: stacked transparency over the real card, inherited colours, Filament elements over ours.
        'css/filament/delivery/directory.css',
        // P-380, the page that explains how the project is built: not one colour of its own - every rule reads a variable
        // of ours written once per theme from Filament's own tokens (HowItIsBuiltTest holds both). NOT measured in a
        // browser: contrast is inherited from tokens other screens use, not looked at on the rendered page.
        'css/filament/how-it-is-built.css',
        // P-420: the scroll strip of the issuance table, a light and a dark colour of its own. Colours chosen, not measured
        // in a browser; a non-text control, so no 4.5:1 is claimed.
        'css/filament/rental/issuance-row.css',
    ];

    /**
     * Files that still have rules without a dark side, and how many (measured 2026-10-16). Not proven readable.
     * Lower the number when a rule gets its dark side; the test tells you.
     */
    private const PENDING = [
        'css/filament/admin-base.css' => 1,
        'css/filament/customers/client-card.css' => 3,
        'css/filament/development.css' => 10,
        'css/filament/rental/catalogue-gallery-editing.css' => 1,
        'css/filament/rental/catalogue-tree.css' => 5,
        'css/filament/rental/catalogue-variants.css' => 7,
        'css/filament/rental/model-capacity.css' => 4,
    ];

    /** Files with no rule that paints a colour at all: nothing to guard, and a rule added there fails the first test below. */
    private const NO_PAINT = [
        'css/filament/admin-filters.css',
        'css/filament/how-rental-works.css',
        // P-383: the instruction page paints no colour at all (opacity and currentColor only).
        'css/filament/new-project.css',
        'css/filament/orders/order-form.css',
        'css/filament/rental/board-groups.css',
        'css/filament/rental/shop-settings.css',
    ];

    /**
     * file => [selector => reason]. A reason says why the rule is right in both themes; it is not "later".
     */
    private const EXEMPT = [
        'css/filament/orders/order-card.css' => [
            '.fi-orders-muted' => '--gray-400 is the muted text of the dark panel already: measured on the dark card it reads above 4.5:1, so it has no light-only ink to turn.',
            '.fi-orders-create-warning' => 'Sets its own ground (amber-100) AND its own ink (brown) together, so it is readable on any page theme: 8.1:1 computed, the same in both. It is a block painted like a note, not text on the panel.',
            '.adm-ord-edit__button' => 'A solid button that sets ground (primary-600) and ink (#fff) together, the same in both themes. Its 3.19:1 is a light-theme matter too, not a dark-theme hole; named in the report of P-298, not decided here.',
            'tr.fi-ta-row.fi-clickable.fi-orders-row-selected:hover' => 'Reads --adm-ord-open, which `.dark .fi-orders-row-selected` redefines, and --adm-row-hover, written once per theme in admin-base.css: both sides are variables, there is no literal to turn.',
        ],
    ];

    public function test_every_stylesheet_is_classified(): void
    {
        $known = array_merge(self::COVERED, array_keys(self::PENDING), self::NO_PAINT);
        $found = array_map(fn (string $f) => $this->relative($f), $this->files());

        $this->assertSame([], array_values(array_diff($found, $known)), 'a new stylesheet is in none of COVERED, PENDING, NO_PAINT: decide which, and give it a dark side');
        $this->assertSame([], array_values(array_diff($known, $found)), 'a file named here is gone: take it out of the list');
        foreach (self::NO_PAINT as $file) {
            $this->assertSame([], $this->paintRules($file), "{$file} is listed as having no painting rule, and now it has");
        }
    }

    public function test_the_parser_sees_the_rules(): void
    {
        $this->assertGreaterThan(30, count($this->paintRules('css/filament/rental/occupancy-board.css')), 'the board file paints about 40 rules; a parser that finds none would pass everything');
        $this->assertGreaterThan(40, count($this->paintRules('css/filament/orders/order-card.css')));
        $this->assertContains('--occ-head', $this->themedVariables(), 'the board writes its surfaces once per theme');
    }

    public function test_a_covered_file_has_no_rule_without_a_dark_side(): void
    {
        foreach (self::COVERED as $file) {
            $offenders = array_values(array_diff($this->withoutDarkSide($file), array_keys(self::EXEMPT[$file] ?? [])));

            $this->assertSame([], $offenders, "{$file}: these rules paint a colour and have no dark side (no `.dark <selector>` rule, no per-theme variable, no exemption with a reason)");
        }
    }

    public function test_every_exemption_is_alive_and_has_a_reason(): void
    {
        foreach (self::EXEMPT as $file => $selectors) {
            $this->assertContains($file, self::COVERED);
            $without = $this->withoutDarkSide($file);

            foreach ($selectors as $selector => $reason) {
                $this->assertContains($selector, $without, "exempt `{$selector}` of {$file} matches no rule that would fail: it has rotted, remove it");
                $this->assertGreaterThan(60, strlen($reason), "the reason of `{$selector}` must say why the rule is right in both themes");
            }
        }
    }

    public function test_the_rules_without_a_dark_side_in_pending_files_do_not_grow(): void
    {
        foreach (self::PENDING as $file => $count) {
            $this->assertCount($count, $this->withoutDarkSide($file), "{$file}: the number of rules without a dark side is pinned at {$count}. More means a new hole; fewer means a fix, so lower the number here.");
        }
    }

    public function test_the_board_writes_each_surface_on_both_sides(): void
    {
        $css = $this->stripped('css/filament/rental/occupancy-board.css');
        preg_match_all('/(?:^|\})\s*:root\s*\{([^{}]*)\}/', $css, $light);
        preg_match_all('/(?:^|\})\s*\.dark\s*\{([^{}]*)\}/', $css, $dark);
        preg_match_all('/(--occ-[\w-]+)\s*:/', implode(';', $light[1]), $l);
        preg_match_all('/(--occ-[\w-]+)\s*:/', implode(';', $dark[1]), $d);

        $this->assertNotEmpty($l[1]);
        $this->assertSame([], array_values(array_diff($l[1], $d[1])), 'a variable of the light block that the dark block does not write');
        $this->assertSame([], array_values(array_diff($d[1], $l[1])), 'a variable of the dark block that the light block does not write');
        $this->assertSame(count($l[1]), count(array_unique($l[1])), 'a variable written twice in one theme drifts apart');
    }

    // --- the reader -------------------------------------------------------------------------------------------

    /** @return list<string> absolute paths */
    private function files(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root().'/resources/css/filament', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() === 'css') {
                $out[] = $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function relative(string $absolute): string
    {
        return substr($absolute, strlen($this->root().'/resources/'));
    }

    private function stripped(string $file): string
    {
        return preg_replace('!/\*.*?\*/!s', '', file_get_contents($this->root().'/resources/'.$file));
    }

    /** @return list<array{0: string, 1: string}> [selector part, declarations] of every rule that has no `@` in its prelude */
    private function rules(string $file): array
    {
        preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $this->stripped($file), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $selector, $body]) {
            foreach (preg_split('/,(?![^(]*\))/', $selector) as $part) {
                $out[] = [trim((string) preg_replace('/\s+/', ' ', $part)), $body];
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: list<array{0: string, 1: string}>}> */
    private function paintRules(string $file): array
    {
        $out = [];
        foreach ($this->rules($file) as [$selector, $body]) {
            if (preg_match_all(self::PAINT, $body, $d, PREG_SET_ORDER)) {
                $out[] = [$selector, array_map(fn (array $x) => [$x[1], trim(str_ireplace('!important', '', $x[2]))], $d)];
            }
        }

        return $out;
    }

    /** @return list<string> variables written both in a `:root` rule and in a `.dark` rule, over all the files */
    private function themedVariables(): array
    {
        $light = $dark = [];
        foreach ($this->files() as $abs) {
            foreach ($this->rules($this->relative($abs)) as [$selector, $body]) {
                preg_match_all('/(--[\w-]+)\s*:/', $body, $names);
                if ($selector === ':root') {
                    array_push($light, ...$names[1]);
                } elseif ($selector === '.dark') {
                    array_push($dark, ...$names[1]);
                }
            }
        }

        return array_values(array_intersect(array_unique($light), array_unique($dark)));
    }

    /** @return list<string> selectors X for which a `.dark X` rule declares a colour, a background or a custom property */
    private function darkTwins(): array
    {
        $out = [];
        foreach ($this->files() as $abs) {
            foreach ($this->rules($this->relative($abs)) as [$selector, $body]) {
                if (str_starts_with($selector, '.dark ') && preg_match('/(?:^|;)\s*(?:color|background|background-color|--[\w-]+)\s*:/', $body)) {
                    $out[] = substr($selector, 6);
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> the selectors of the file that paint a colour in the light and have no dark side */
    private function withoutDarkSide(string $file): array
    {
        $themed = $this->themedVariables();
        $twins = $this->darkTwins();
        $out = [];

        foreach ($this->paintRules($file) as [$selector, $declarations]) {
            if (str_starts_with($selector, '.dark') || in_array($selector, $twins, true)) {
                continue;
            }
            foreach ($declarations as [, $value]) {
                $keyword = preg_match('/^(inherit|transparent|currentColor|none|unset|initial)$/i', $value) === 1;
                $variable = preg_match('/^var\((--[\w-]+)\)$/', $value, $v) === 1 && in_array($v[1], $themed, true);
                if (! $keyword && ! $variable) {
                    $out[] = $selector;
                    break;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
