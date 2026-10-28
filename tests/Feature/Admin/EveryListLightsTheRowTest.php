<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Providers\AppServiceProvider;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * docs/tasks/P-284-twelve-lists-of-fifteen-do-not-light-the-row.md, ADR 0032: every list lights the row under the
 * pointer, with the one shade of the orders list (P-275).
 *
 * THE GUARD. A table in the views is lit when it (or the wrapper right before it) carries `adm-rows` AND the
 * registered stylesheets really contain the rule that paints it: a class with no rule in the styles is the same as no
 * class, so the class is only half of the proof. A table that is neither lit nor named in EXEMPT with a reason is a
 * new list nobody decided about, and it fails here. EXEMPT is checked for rot too: a name that matches no table fails.
 *
 * Not provable here: that the shade is visible to an eye, and `:hover` itself (a test has no mouse). The computed
 * background with and without the pointer was measured in Chromium with a real mouse move; the numbers are in the
 * report of the card, not in this file.
 */
class EveryListLightsTheRowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A table that is not a list of records, or lights its rows by a rule of its own.
     * view file (below resources/views/) => [marker found in the table's own tag => reason in one line].
     * A reason that starts with "OWN RULE" is also checked: the rule must exist in the styles.
     * `filament/orders/items.blade.php` stood here until P-288 with the reason "OWN RULE `.adm-ord-item-row:hover`", which covered
     * BOTH of its tables (rental and sale) while the class of the row was put on the rental rows alone: 153 sale rows in
     * 122 orders lit nothing. The file has ONE `<table` in its source and TWO in the page (one per group, in a loop). The
     * reason now says where the class stands (on the group, which wraps the table) and two tests keep it true: the source
     * (test_the_lines_of_an_order_are_lit_by_their_group) and the page over HTTP, for both groups.
     *
     * @var array<string, array<string, string>>
     */
    private const EXEMPT = [
        'filament/rental/how-rental-works.blade.php' => ['adm-how-table' => 'a reference table in the manual of the rental, not records'],
        'filament/pages/how-it-is-built.blade.php' => ['adm-arch-table' => 'reference tables of the page that explains the project (P-380): connections, places, agents, commands; facts to read, not records to open'],
        'filament/rental/fleet/occupancy-board.blade.php' => ['occ-board' => 'the occupancy grid: a cell is the crossing of two axes, not a record'],
        'filament/orders/items.blade.php' => ['fi-orders-table' => 'WRAPPER: `adm-rows` stands on the group `div.fi-orders-group`, which wraps the one table the loop draws for each of rental and sale (P-288)'],
        'filament/rental/fleet/model-capacity.blade.php' => ['adm-cap-table' => 'OWN RULE `.adm-cap-table tbody tr:hover` (P-171), a blue shade of its own, see the report of P-284'],
    ];

    /** @var array<string, string> selector => body, comments stripped, whitespace folded */
    private function rules(): array
    {
        $files = (new ReflectionClassConstant(AppServiceProvider::class, 'ADMIN_STYLESHEETS'))->getValue();
        $this->assertNotSame([], $files);

        $rules = [];
        foreach ($files as $file) {
            $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path($file)));
            preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $m, PREG_SET_ORDER);
            foreach ($m as $rule) {
                foreach (explode(',', $rule[1]) as $one) {
                    $rules[trim(preg_replace('/\s+/', ' ', $one))] = trim(preg_replace('/\s+/', ' ', $rule[2]));
                }
            }
        }

        return $rules;
    }

    /** @return array<string, string> the rules with a hover on a row that name $class */
    private function hoverRulesOf(string $class): array
    {
        return array_filter(
            $this->rules(),
            fn ($body, $selector) => str_contains($selector, '.'.$class) && preg_match('/\btr[^ ]*:hover$/', $selector) === 1 && str_contains($body, 'background'),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /** @return list<string> every selector of every stylesheet that paints a row under the pointer */
    private function rowHoverSelectors(): array
    {
        return array_keys(array_filter(
            $this->rules(),
            fn ($body, $selector) => preg_match('/:hover$/', $selector) === 1
                && preg_match('/\btr\b|\.fi-ta-row/', $selector) === 1
                && preg_match('/background/', $body) === 1,
            ARRAY_FILTER_USE_BOTH
        ));
    }

    /** @return array<string, string> theme-selector (":root" / ".dark") => value of `--adm-row-hover`, over all the stylesheets; a second definition lands in the list too */
    private function shadeDefinitions(): array
    {
        $files = (new ReflectionClassConstant(AppServiceProvider::class, 'ADMIN_STYLESHEETS'))->getValue();
        $found = [];
        foreach ($files as $file) {
            $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path($file)));
            preg_match_all('/([^{}@]+)\{[^{}]*?--adm-row-hover\s*:\s*([^;}]+)/', $css, $m, PREG_SET_ORDER);
            foreach ($m as $def) {
                $found[] = [$file, trim($def[1]), trim(preg_replace('/\s+/', ' ', $def[2]))];
            }
        }

        return $found;
    }

    /** The specificity of a selector as [ids, classes + pseudo-classes + attributes, elements]. */
    private function specificity(string $selector): array
    {
        $s = preg_replace('/::?(?:before|after)/', '', $selector);
        $ids = preg_match_all('/#[\w-]+/', $s);
        $classes = preg_match_all('/\.[\w-]+|:[\w-]+(?:\([^)]*\))?|\[[^\]]+\]/', $s);
        $elements = preg_match_all('/(?:^|[\s>+~])[a-z][a-z0-9]*/', $s);

        return [$ids, $classes, $elements];
    }

    /** @return list<array{file: string, tag: string, before: string}> every table of the views and its tag */
    private function tables(): array
    {
        $found = [];
        $root = resource_path('views');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (! str_ends_with($path, '.blade.php') || str_starts_with($path, 'sites/')) {
                continue;
            }
            $text = file_get_contents($file->getPathname());
            // Blade comments are not markup: the words "<table>" in a docblock are no table.
            $text = preg_replace('/\{\{--.*?--\}\}/s', '', $text);
            $last = 0;
            preg_match_all('/<table\b[^>]*>/', $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$tag, $offset]) {
                $found[] = ['file' => $path, 'tag' => $tag, 'before' => substr($text, max($last, $offset - 300), $offset - max($last, $offset - 300))];
                $last = $offset;
            }
        }

        return $found;
    }

    private function lit(array $table): bool
    {
        return str_contains($table['tag'], 'adm-rows') || str_contains($table['before'], 'class="adm-rows"');
    }

    private function exemption(array $table): ?string
    {
        foreach (self::EXEMPT[$table['file']] ?? [] as $marker => $reason) {
            if (str_contains($table['tag'], $marker)) {
                return $marker;
            }
        }

        return null;
    }

    public function test_every_table_of_the_views_is_lit_or_named_as_an_exception(): void
    {
        $tables = $this->tables();
        $this->assertGreaterThan(14, count($tables), 'the scan found the views');

        $loose = [];
        foreach ($tables as $table) {
            if (! $this->lit($table) && $this->exemption($table) === null) {
                $loose[] = $table['file'].'  '.$table['tag'];
            }
        }
        $this->assertSame([], $loose, 'a table with no `adm-rows` and no named exception: a list nobody decided about (ADR 0032)');
    }

    public function test_the_exceptions_have_a_reason_and_still_match_a_table(): void
    {
        $tables = $this->tables();
        foreach (self::EXEMPT as $file => $markers) {
            foreach ($markers as $marker => $reason) {
                $this->assertNotSame('', trim($reason), "{$file}: {$marker} has no reason");
                $this->assertTrue(
                    collect($tables)->contains(fn ($t) => $t['file'] === $file && str_contains($t['tag'], $marker)),
                    "{$file}: the exception '{$marker}' matches no table any more; remove it",
                );
            }
        }
    }

    public function test_no_table_is_built_in_php_where_the_scan_of_the_views_cannot_see_it(): void
    {
        $inPhp = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (str_ends_with($file->getPathname(), '.php') && str_contains(file_get_contents($file->getPathname()), '<table')) {
                $inPhp[] = $file->getPathname();
            }
        }
        $this->assertSame([], $inPhp);
    }

    public function test_the_class_has_a_rule_in_the_styles_and_it_is_a_rule_of_the_body_rows_only(): void
    {
        $rules = $this->hoverRulesOf('adm-rows');

        $plain = array_filter($rules, fn ($b, $s) => ! str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH);
        $this->assertCount(1, $plain, 'one rule for both themes: the shade is a variable that changes with the theme (P-288)');

        foreach ($rules as $selector => $body) {
            $this->assertStringContainsString('tbody', $selector, 'the rows of the body: the head and the closing row are not records');
            $this->assertDoesNotMatchRegularExpression('/thead|tfoot|\bth\b/', $selector);
        }
    }

    /**
     * P-288. The shade of the pointer is written ONCE PER THEME, as a variable, and everything that paints a row under the
     * pointer reads it. P-284 had raised the shade in one file and left 5% in another (the lines of an order and
     * Filament's own lists), and a test of that card pinned the difference with `assertNotSame`: "the shades are different".
     * The claim is turned round: a second definition, a second shade, or a literal in a rule instead of the variable fails here.
     */
    public function test_the_shade_is_written_once_per_theme_and_every_row_hover_reads_it(): void
    {
        $defs = $this->shadeDefinitions();
        $this->assertCount(2, $defs, 'one definition for the light and one for the dark, in all the stylesheets together');
        $this->assertSame('css/filament/admin-base.css', $defs[0][0]);
        $this->assertSame('css/filament/admin-base.css', $defs[1][0]);
        $this->assertSame(
            [':root' => 'color-mix(in srgb, var(--gray-500) 12%, transparent)', '.dark' => 'color-mix(in srgb, white 8%, transparent)'],
            [$defs[0][1] => $defs[0][2], $defs[1][1] => $defs[1][2]],
        );

        // The two literals of the shade stand nowhere else: not in a rule, not in another file.
        $files = (new ReflectionClassConstant(AppServiceProvider::class, 'ADMIN_STYLESHEETS'))->getValue();
        $all = '';
        foreach ($files as $file) {
            $all .= preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path($file)))."\n";
        }
        $this->assertSame(1, substr_count($all, 'var(--gray-500) 12%'), 'the light shade is written once');
        $this->assertSame(1, substr_count($all, 'white 8%'), 'the dark shade is written once');

        // Every rule that paints a row under the pointer reads the variable; the one named exception is the blue of P-171.
        $rules = $this->rules();
        $own = ['.adm-cap-table tbody tr:hover' => 'P-171, the blue shade of the capacity table, a named exception (ADR 0032)'];
        $selectors = $this->rowHoverSelectors();
        $this->assertGreaterThanOrEqual(8, count($selectors), 'the scan found the rules');
        foreach ($selectors as $selector) {
            if (isset($own[$selector])) {
                continue;
            }
            $this->assertStringContainsString('var(--adm-row-hover)', $rules[$selector], "`{$selector}` paints a row under the pointer without the variable: a second shade");
            $this->assertStringNotContainsString('var(--gray-50)', $rules[$selector], "`{$selector}`: gray-50 is the old 5%");
        }
        foreach (array_keys($own) as $selector) {
            $this->assertArrayHasKey($selector, $rules, 'the named exception still exists; remove it from the list when it goes');
        }

        // And the rules that must exist, by name: the lists, Filament's tables, a ticked row and the open order.
        foreach ([
            '.adm-rows.adm-rows.adm-rows tbody tr:hover',
            '.fi-ta-row.fi-clickable:not(.fi-selected):hover',
            '.fi-ta-row.fi-clickable.fi-selected:hover',
            'tr.fi-ta-row.fi-clickable.fi-orders-row-selected:hover',
        ] as $selector) {
            $this->assertContains($selector, $selectors, "no rule `{$selector}`");
        }
    }

    public function test_the_old_rule_of_the_lines_is_gone_and_filaments_own_hover_is_outranked(): void
    {
        $rules = $this->rules();
        $this->assertArrayNotHasKey('.adm-ord-item-row:hover', $rules);
        $this->assertArrayNotHasKey('.dark .adm-ord-item-row:hover', $rules);

        $filament = file_get_contents(public_path('css/filament/filament/app.css'));
        $this->assertStringContainsString('.fi-ta-row.fi-clickable:hover{background-color:var(--gray-50)}', $filament, 'Filament\'s own hover is the 5% we replace');
        // Filament keeps its rules in a cascade layer, ours are not in one: ours win at any specificity, so no !important.
        $this->assertStringContainsString('@layer components{', $filament);
        foreach (['css/filament/admin-base.css', 'css/filament/orders/order-card.css'] as $file) {
            $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path($file)));
            $this->assertStringNotContainsString('@layer', $css, 'our rules stay outside a layer: that is why they outrank Filament\'s');
        }
        $orderCard = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path('css/filament/orders/order-card.css')));
        $this->assertStringNotContainsString('!important', $orderCard);
        $base = preg_replace('/\[x-cloak\]\s*\{[^}]*\}/', '', preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path('css/filament/admin-base.css'))));
        $this->assertStringNotContainsString('!important', $base, 'the only !important of the file is the x-cloak rule (P-21)');

        // The open order: its tone is one variable read twice, and it outranks the flat rule it also matches.
        $this->assertGreaterThan(
            $this->specificity('.fi-ta-row.fi-clickable:not(.fi-selected):hover'),
            $this->specificity('tr.fi-ta-row.fi-clickable.fi-orders-row-selected:hover'),
        );
        $open = $rules['tr.fi-ta-row.fi-clickable.fi-orders-row-selected:hover'];
        $this->assertStringContainsString('background-color: var(--adm-ord-open)', $open, 'the tone stays, the shade goes above it');
        $this->assertStringContainsString('linear-gradient(var(--adm-row-hover), var(--adm-row-hover))', $open);
        $this->assertSame(1, preg_match('/\.fi-orders-row-selected\s*\{\s*--adm-ord-open: var\(--primary-50\);/', file_get_contents(resource_path('css/filament/orders/order-card.css'))));
    }

    /**
     * P-284, reopened: the step under the pointer is measured in bytes, not in percent. Constants are the values read
     * from a real Chromium (Filament's tokens): the card is white (255) in the light and gray-900 (24,24,27) in the
     * dark, gray-500 is #71717a (113). The measured bytes are in the report; this test keeps the INEQUALITIES so that
     * a weaker shade goes red: the hover moves a plain row by more than the stencil of the journal (P-271, 8 over
     * white), a plain lit row is at least 5 apart from a stripe row, and it stays under the tone of the dates (P-267).
     */
    public function test_the_step_under_the_pointer_is_stronger_than_the_stencil_and_weaker_than_the_tones(): void
    {
        $rules = $this->rules();
        $defs = [];
        foreach ($this->shadeDefinitions() as [$unused, $selector, $value]) {
            $defs[$selector] = $value;
        }
        $share = fn (string $css, string $colour): float => (float) (preg_match('/color-mix\(in srgb, '.preg_quote($colour, '/').' (\d+)%/', $css, $m) ? $m[1] : $this->fail("no {$colour} share in {$css}")) / 100;

        foreach (['light' => 255, 'dark' => 24] as $theme => $ground) {
            $dark = $theme === 'dark';
            $hover = $defs[$dark ? '.dark' : ':root'];
            $stencil = $rules[$dark ? '.dark .adm-ord-journal .fi-orders-table tbody tr:nth-child(even)' : '.adm-ord-journal .fi-orders-table tbody tr:nth-child(even)'];
            $tone = $rules[$dark ? '.dark .adm-ord-dates--more' : '.adm-ord-dates--more'];

            $gray = 113;
            $hoverShare = $share($hover, $dark ? 'white' : 'var(--gray-500)');
            $hoverInk = $dark ? 255 : $gray;
            $stencilShare = $share($stencil, 'var(--gray-500)');
            $toneShare = $share($tone, 'var(--gray-500)');

            $hoverStep = abs($hoverInk - $ground) * $hoverShare;
            $stencilStep = abs($gray - $ground) * $stencilShare;

            // Stronger than the stencil: the card asks for "noticeably more than 8" over white.
            $this->assertGreaterThan($stencilStep * 1.5, $hoverStep, "{$theme}: the pointer must move a plain row by clearly more than the stencil does");
            $this->assertGreaterThan(8, $hoverStep, "{$theme}: more than the 8 bytes of the stencil over white");

            // A plain lit row is at least 5 bytes from a stripe row (not mistaken for it).
            $lit = $dark ? $ground + $hoverStep : $ground - $hoverStep;
            $stripe = $dark ? $ground + $stencilStep : $ground - $stencilStep;
            $this->assertGreaterThanOrEqual(5, abs($lit - $stripe), "{$theme}: a lit plain row is told from a stripe row");

            // Not louder than the tone of the dates, which speaks about the order.
            $this->assertLessThan($toneShare, $hoverShare, "{$theme}: the hover is quieter than the tone of the dates (P-267)");
        }
    }

    public function test_the_hover_outweighs_every_stencil_on_the_rows_it_lights(): void
    {
        $rules = $this->rules();
        $stencils = array_filter($rules, fn ($body, $selector) => str_contains($selector, 'nth-child(even)') && str_contains($body, 'background') && ! str_contains($selector, ':hover'), ARRAY_FILTER_USE_BOTH);
        $this->assertGreaterThanOrEqual(3, count($stencils), 'the journal of an order, light and dark, and the capacity table (it has no dark stripe)');

        $hovers = $this->hoverRulesOf('adm-rows');
        $plain = array_keys(array_filter($hovers, fn ($b, $s) => ! str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH));
        $striped = array_keys(array_filter($hovers, fn ($b, $s) => str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH));
        $this->assertCount(1, $plain);

        foreach ($stencils as $stencil => $unused) {
            $dark = str_contains($stencil, '.dark');
            $list = str_contains($stencil, 'adm-ord-journal') ? 'adm-ord-journal' : 'adm-cap-table';

            // The rows that carry the stencil are lit by the rule of their list: it must outweigh the stencil wherever
            // the stencil applies (the light stencil applies in the dark too).
            $mine = array_filter($striped, fn ($s) => str_contains($s, $list) && (! $dark || str_contains($s, '.dark')));
            $this->assertNotSame([], $mine, "no hover rule for the stripe rows of `{$stencil}`");
            foreach ($mine as $hover) {
                $this->assertGreaterThan($this->specificity($stencil), $this->specificity($hover), "the hover `{$hover}` would lose to the stencil `{$stencil}` on the stripe rows, where the eye needs it");
            }

            // The plain rule has to beat the light stencils, which are not covered by a rule of their own on every theme.
            if (! $dark) {
                $this->assertGreaterThan($this->specificity($stencil), $this->specificity($plain[0]));
            }
        }
    }

    public function test_the_two_striped_lists_lay_the_hover_under_their_stripe(): void
    {
        $rules = $this->rules();
        $own = $this->hoverRulesOf('adm-rows');
        $striped = array_filter($own, fn ($b, $s) => str_contains($s, 'nth-child(even)'), ARRAY_FILTER_USE_BOTH);

        $this->assertCount(3, $striped, 'the journal of an order, light and dark (two stripe colours), and the lost demand (one stripe colour, one rule)');
        $plain = array_values(array_filter($own, fn ($b, $s) => ! str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH))[0];
        foreach ($striped as $selector => $body) {
            $this->assertStringContainsString('var(--adm-row-hover)', $body, 'the same shade underneath: the variable');
            $this->assertStringContainsString('color-mix(', $body);
            $this->assertNotSame($plain, $body, 'a stripe row is not flat');
        }
    }

    public function test_an_exception_with_a_rule_of_its_own_has_it_in_the_styles(): void
    {
        $rules = $this->rules();
        $this->assertArrayHasKey('.adm-cap-table tbody tr:hover', $rules);
        $this->assertStringContainsString('background', $rules['.adm-cap-table tbody tr:hover']);
    }

    public function test_the_order_card_over_http_carries_the_class_on_the_events_and_the_deposit(): void
    {
        $client = Client::create(['name' => 'Підсвітка Клієнт', 'phone' => '+38 (050) 284-20-33', 'phone_key' => '502842033', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '803', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
        foreach ([1, 2, 3] as $i) {
            OrderEvent::create(['order_id' => $order->id, 'type' => OrderEventType::Comment, 'occurred_at' => sprintf('2026-10-01 10:%02d:00', $i), 'note' => "Запис {$i}"]);
        }
        $this->actingAs(User::factory()->fullAccess()->create());

        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $x = new DOMXPath($doc);
        $lit = 'ancestor-or-self::*[contains(concat(" ", normalize-space(@class), " "), " adm-rows ")]';

        $this->assertSame(3, $x->query("//table[{$lit}]//tbody/tr[td[contains(., 'Запис')]]")->length, 'the three events are under the class');
        $this->assertSame(0, $x->query("//tfoot[{$lit}] | //thead[{$lit}]//th[0]")->length, 'no closing row under the class');
    }

    /**
     * P-288. The lines of an order are two tables, rental and sale, and for a month only the first lit under the pointer:
     * the class of the row was put on rental rows alone (153 sale rows in 122 orders), and the exception of this guard
     * was named by file and table class, so it covered the second table too. Over HTTP, both groups, every row of the
     * body is under `adm-rows`; the closing row of the rental group is a `tfoot` and is not a row of the body.
     */
    public function test_the_lines_of_an_order_are_lit_by_their_group(): void
    {
        $text = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(resource_path('views/filament/orders/items.blade.php')));

        $this->assertSame(1, preg_match_all('/<table\b/', $text), 'one table in the source, drawn once per group');
        $this->assertSame(1, preg_match_all('/<div class="fi-orders-group adm-rows" data-group=/', $text), 'and the group that wraps it carries the class, with no condition on the kind');
        $this->assertDoesNotMatchRegularExpression('/<(div|table|tr)\b[^>]*@if[^>]*adm-rows/', $text);
        $this->assertMatchesRegularExpression('/<tbody>.*?<tr>/s', $text, 'the row of the body has no class of its own, and so no condition on the kind (it was `@if ($key === \'rental\') class=...`)');
    }

    public function test_both_groups_of_the_lines_of_an_order_are_lit_over_http(): void
    {
        $client = Client::create(['name' => 'Підсвітка Клієнт Три', 'phone' => '+38 (050) 288-20-35', 'phone_key' => '502882035', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '2000', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        foreach ([OrderItemKind::Rental, OrderItemKind::Rental, OrderItemKind::Sale, OrderItemKind::Sale] as $i => $kind) {
            OrderItem::create(['order_id' => $order->id, 'kind' => $kind, 'name_snapshot' => "Рядок {$i}", 'unit_price' => 500, 'quantity' => 1, 'total_price' => 500]);
        }
        $this->actingAs(User::factory()->fullAccess()->create());

        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $x = new DOMXPath($doc);
        $lit = 'ancestor-or-self::*[contains(concat(" ", normalize-space(@class), " "), " adm-rows ")]';

        foreach (['rental', 'sale'] as $group) {
            $rows = $x->query("//div[@data-group='{$group}']//table//tbody/tr");
            $this->assertSame(2, $rows->length, "the {$group} group has its two rows");
            $this->assertSame(2, $x->query("//div[@data-group='{$group}'][{$lit}]//table//tbody/tr")->length, "both {$group} rows are under the class");
        }
        $this->assertSame(0, $x->query("//div[@data-group]//tfoot//tr[contains(@class, 'adm-rows')]")->length);
    }

    public function test_the_client_card_over_http_lights_the_orders_of_the_client(): void
    {
        $client = Client::create(['name' => 'Підсвітка Клієнт Два', 'phone' => '+38 (050) 284-20-34', 'phone_key' => '502842034', 'source_site' => 'prokat']);
        foreach ([1, 2] as $unused) {
            Order::create([
                'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
                'currency' => 'UAH', 'total_amount' => '803', 'discount_amount' => '0', 'shipping_amount' => '0',
            ]);
        }
        $this->actingAs(User::factory()->fullAccess()->create());

        $html = $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->getContent();
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $x = new DOMXPath($doc);

        $this->assertSame(2, $x->query('//table[contains(concat(" ", normalize-space(@class), " "), " adm-rows ")]//tbody/tr')->length);
    }
}
