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
     *
     * @var array<string, array<string, string>>
     */
    private const EXEMPT = [
        'filament/rental/how-rental-works.blade.php' => ['adm-how-table' => 'a reference table in the manual of the rental, not records'],
        'filament/rental/fleet/occupancy-board.blade.php' => ['occ-board' => 'the occupancy grid: a cell is the crossing of two axes, not a record'],
        'filament/rental/fleet/model-capacity.blade.php' => ['adm-cap-table' => 'OWN RULE `.adm-cap-table tbody tr:hover` (P-171), a blue shade of its own, see the report of P-284'],
        'filament/orders/items.blade.php' => ['fi-orders-table' => 'OWN RULE `.adm-ord-item-row:hover` (P-275); its closing row is a tfoot'],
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

        $light = array_filter($rules, fn ($b, $s) => ! str_contains($s, '.dark') && ! str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH);
        $dark = array_filter($rules, fn ($b, $s) => str_contains($s, '.dark') && ! str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH);
        $this->assertCount(1, $light, 'one rule for the light, painted by the styles');
        $this->assertCount(1, $dark, 'and one for the dark');

        foreach ($rules as $selector => $body) {
            $this->assertStringContainsString('tbody', $selector, 'the rows of the body: the head and the closing row are not records');
            $this->assertDoesNotMatchRegularExpression('/thead|tfoot|\bth\b/', $selector);
        }
    }

    public function test_the_shade_is_the_value_of_the_orders_list_and_of_the_lines(): void
    {
        $rules = $this->rules();
        $plain = fn (array $set, bool $dark) => array_values(array_filter(array_keys($set), fn ($s) => str_contains($s, '.dark') === $dark && ! str_contains($s, 'nth-child')))[0];
        $own = $this->hoverRulesOf('adm-rows');

        $lightOwn = $rules[$plain($own, false)];
        $darkOwn = $rules[$plain($own, true)];
        $lightLines = $rules['.adm-ord-item-row:hover'];
        $darkLines = $rules['.dark .adm-ord-item-row:hover'];

        // P-284, reopened 2026-10-14: the shade is NO LONGER the one of the lines (P-275) and of Filament's own list
        // (both 5%, 5 of 255 over white): that step was weaker than the stencil it must show on. The lines and the
        // orders list are not in this card and keep their value; the difference is asserted so that nobody "aligns"
        // one to the other without deciding it.
        $this->assertSame('background-color: color-mix(in srgb, var(--gray-500) 12%, transparent);', $lightOwn);
        $this->assertSame('background-color: color-mix(in srgb, white 8%, transparent);', $darkOwn);
        $this->assertSame('background-color: var(--gray-50);', $rules['.adm-ord-item-row:hover']);
        $this->assertSame('background-color: color-mix(in srgb, white 5%, transparent);', $rules['.dark .adm-ord-item-row:hover']);
        $this->assertNotSame($rules['.adm-ord-item-row:hover'], $lightOwn);

        $filament = file_get_contents(public_path('css/filament/filament/app.css'));
        $this->assertStringContainsString('.fi-ta-row.fi-clickable:hover{background-color:var(--gray-50)}', $filament);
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
        $own = $this->hoverRulesOf('adm-rows');
        $share = fn (string $css, string $colour): float => (float) (preg_match('/color-mix\(in srgb, '.preg_quote($colour, '/').' (\d+)%/', $css, $m) ? $m[1] : $this->fail("no {$colour} share in {$css}")) / 100;

        foreach (['light' => 255, 'dark' => 24] as $theme => $ground) {
            $dark = $theme === 'dark';
            $key = fn (array $set, bool $stripe) => array_values(array_filter(array_keys($set), fn ($s) => str_contains($s, '.dark') === $dark && str_contains($s, 'nth-child') === $stripe))[0];
            $hover = $rules[$key($own, false)];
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

        $plain = array_filter($this->hoverRulesOf('adm-rows'), fn ($b, $s) => ! str_contains($s, 'nth-child'), ARRAY_FILTER_USE_BOTH);
        foreach ($stencils as $stencil => $unused) {
            $dark = str_contains($stencil, '.dark');
            $hover = array_keys(array_filter($plain, fn ($b, $s) => str_contains($s, '.dark') === $dark, ARRAY_FILTER_USE_BOTH))[0];
            $this->assertGreaterThan($this->specificity($stencil), $this->specificity($hover), "the hover would lose to the stencil `{$stencil}` on the stripe rows, where the eye needs it");
        }
    }

    public function test_the_two_striped_lists_lay_the_hover_under_their_stripe(): void
    {
        $rules = $this->rules();
        $own = $this->hoverRulesOf('adm-rows');
        $striped = array_filter($own, fn ($b, $s) => str_contains($s, 'nth-child(even)'), ARRAY_FILTER_USE_BOTH);

        $this->assertCount(4, $striped, 'the journal of an order and the lost demand, light and dark');
        foreach ($striped as $selector => $body) {
            $this->assertStringContainsString(str_contains($selector, '.dark') ? 'white 8%' : 'var(--gray-500) 12%', $body, 'the same shade underneath');
            $this->assertNotSame($rules[str_contains($selector, '.dark') ? '.dark .adm-ord-item-row:hover' : '.adm-ord-item-row:hover'], $body, 'a stripe row is not flat');
        }
    }

    public function test_an_exception_with_a_rule_of_its_own_has_it_in_the_styles(): void
    {
        $rules = $this->rules();
        $this->assertArrayHasKey('.adm-ord-item-row:hover', $rules);
        $this->assertArrayHasKey('.adm-cap-table tbody tr:hover', $rules);
        $this->assertStringContainsString('background', $rules['.adm-cap-table tbody tr:hover']);
    }

    public function test_the_order_card_over_http_carries_the_class_on_the_events_and_the_deposit_and_not_on_the_lines(): void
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
        $this->assertSame(0, $x->query("//tr[contains(@class,'adm-ord-item-row')][{$lit}]")->length, 'the lines keep their own rule, not this one');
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
