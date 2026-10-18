<?php

namespace Tests\Feature\Delivery;

use Filament\Support\Colors\Color;
use PHPUnit\Framework\TestCase;

/**
 * docs/tasks/P-361-in-the-light-theme-the-warning-is-invisible.md. The two states of the directory screen must differ
 * at a glance in the LIGHT theme, and the dark theme must not lose what it had. The colours are the panel's own
 * palette (Amber = warning, Green = success, Zinc = gray, the ColorManager defaults), taken from the variables of
 * resources/css/filament/delivery/directory.css, converted from oklch to sRGB and compared by WCAG relative
 * luminance. This is a calculation, not a measurement in a browser.
 */
class NovaPoshtaDirectoryContrastTest extends TestCase
{
    public function test_light_warning_differs_from_ok_and_from_the_page_by_at_least_three_to_one(): void
    {
        $page = $this->palette('gray', 50);
        $ok = $this->token('root', 'ok-bg');
        $warn = $this->token('root', 'warn-bg');
        $edge = $this->token('root', 'warn-edge');

        $this->assertGreaterThanOrEqual(3.0, $this->contrast($warn, $ok), 'warning vs ok');
        $this->assertGreaterThanOrEqual(3.0, $this->contrast($edge, $page), 'edge vs page');
        $this->assertGreaterThanOrEqual(3.0, $this->contrast($warn, $page), 'warning vs page');
    }

    public function test_light_text_keeps_at_least_what_it_had_before(): void
    {
        $this->assertGreaterThanOrEqual(8.6, $this->contrast($this->token('root', 'ok-bg'), $this->token('root', 'ok-ink')));
        $this->assertGreaterThanOrEqual(8.16, $this->contrast($this->token('root', 'warn-bg'), $this->token('root', 'warn-ink')));
        $this->assertGreaterThanOrEqual(7.4, $this->contrast($this->palette('gray', 50), $this->token('root', 'muted')));
    }

    public function test_dark_edge_stays_where_it_was(): void
    {
        $edge = $this->token('dark', 'warn-edge');

        $this->assertGreaterThanOrEqual(8.26, $this->contrast($edge, $this->palette('gray', 900)));
        $this->assertGreaterThanOrEqual(9.27, $this->contrast($edge, $this->palette('gray', 950)));
    }

    private function palette(string $family, int $shade): array
    {
        $colours = ['warning' => Color::Amber, 'success' => Color::Green, 'gray' => Color::Zinc][$family];
        preg_match('/oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)/', $colours[$shade], $m);
        [$L, $C, $h] = [(float) $m[1], (float) $m[2], deg2rad((float) $m[3])];
        $a = $C * cos($h);
        $b = $C * sin($h);
        $l = ($L + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $mm = ($L - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($L - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return array_map(function ($x) {
            $x = min(1, max(0, $x));

            return $x <= 0.0031308 ? 12.92 * $x : 1.055 * $x ** (1 / 2.4) - 0.055;
        }, [
            4.0767416621 * $l - 3.3077115913 * $mm + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $mm - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $mm + 1.7076147010 * $s,
        ]);
    }

    /** The colour a variable of the `:root` or `.dark` block resolves to, from the stylesheet text. */
    private function token(string $block, string $name): array
    {
        $css = file_get_contents(dirname(__DIR__, 3).'/resources/css/filament/delivery/directory.css');
        $start = strpos($css, $block === 'dark' ? "\n.dark {" : "\n:root {");
        $end = strpos($css, "\n}", $start);
        $found = preg_match('/--adm-np-'.preg_quote($name).':\s*var\(--(\w+)-(\d+)\);/', substr($css, $start, $end - $start), $m);
        $this->assertSame(1, $found, "--adm-np-{$name} in {$block}");

        return $this->palette($m[1], (int) $m[2]);
    }

    private function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(fn ($v) => $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $rgb);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private function contrast(array $x, array $y): float
    {
        $hi = max($this->luminance($x), $this->luminance($y));
        $lo = min($this->luminance($x), $this->luminance($y));

        return ($hi + 0.05) / ($lo + 0.05);
    }
}
