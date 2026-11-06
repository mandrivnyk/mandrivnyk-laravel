<?php

namespace Tests\Feature\Support;

use App\Filament\Pages\Journal;
use App\Models\User;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Modules\Rental\Models\RentalTariff;
use App\Support\DateInput;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-280 (third time after P-154), widened by P-340: every date field in the project, in the panel and on
 * the storefront, opens its calendar from a click anywhere in the field. In the panel (Alpine) that means
 * carrying {@see DateInput::OPEN_ON_CLICK}; on the storefront (no Alpine, P-348) it means the `data-date-input`
 * hook plus the plain listener in `public/js`. The two are linked by behaviour, not by text, and this guard
 * stands at both ends of the storefront contract. It scans the whole `resources/views` and `app` trees, so a
 * new date field cannot go around it.
 *
 * Two components may write `type="date"`: <x-admin.date-input> (panel) and <x-storefront.date-input>
 * (storefront, no Filament wrapper because the storefront does not load the admin CSS). Being on that list
 * proves nothing by itself: the guard RENDERS both and demands the rule on a real date input.
 */
class DateInputRuleTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const COMPONENTS = [
        'resources/views/components/admin/date-input.blade.php',
        'resources/views/components/storefront/date-input.blade.php',
    ];

    public function test_no_view_writes_a_date_input_by_hand_except_the_two_components(): void
    {
        $found = [];
        foreach ((new Finder)->files()->in(base_path('resources/views'))->name('*.blade.php') as $file) {
            $relative = 'resources/views/'.$file->getRelativePathname();
            if (in_array($relative, self::COMPONENTS, true)) {
                continue;
            }
            if (preg_match('/type\s*=\s*["\']\s*date|[\'"]type[\'"]\s*=>\s*[\'"]date/i', $file->getContents())) {
                $found[] = $relative;
            }
        }

        $this->assertSame([], $found, 'Every date field must be <x-admin.date-input> (panel) or <x-storefront.date-input> (storefront), which carry the click-to-open rule (P-280, P-340). Raw type="date" in: '.implode(', ', $found));
    }

    public function test_the_panel_component_renders_a_real_date_input_carrying_the_alpine_rule(): void
    {
        $html = Blade::render('<x-admin.date-input name="d" />');
        $this->assertSame(1, preg_match_all('/<input[^>]*type="date"[^>]*>/', $html, $inputs));
        $this->assertStringContainsString('x-on:click="'.e(DateInput::OPEN_ON_CLICK).'"', $inputs[0][0]);
        $this->assertStringContainsString('name="d"', $inputs[0][0]);
    }

    /**
     * P-348, the end of the storefront contract that the component prints. The other end is the listener in
     * public/js, below. The storefront has no Alpine, so the component prints the hook and NOT an `x-on:click`
     * (an Alpine expression over `$el` that no script there would ever run).
     */
    public function test_the_storefront_component_prints_the_hook_and_no_alpine_attribute(): void
    {
        $html = Blade::render('<x-storefront.date-input name="d" />');
        $this->assertSame(1, preg_match_all('/<input[^>]*type="date"[^>]*>/', $html, $inputs));
        $this->assertStringContainsString(' data-date-input', $inputs[0][0]);
        $this->assertStringContainsString('name="d"', $inputs[0][0]);
        $this->assertStringNotContainsString('x-on:', $html);
        $this->assertStringNotContainsString('fi-', $html, 'the storefront does not load the admin CSS');
    }

    public function test_the_product_page_hands_out_date_fields_with_the_hook_and_without_alpine(): void
    {
        // The calculator is printed only for a product that has a tariff.
        $product = $this->product('rule-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 1]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $html = $this->get($this->at('/product/rule-tent/'))->assertOk()->getContent();

        $this->assertSame(2, preg_match_all('/<input[^>]*type="date"[^>]*data-date-input[^>]*>/', $html), 'both calculator dates carry the hook');
        $this->assertSame(0, substr_count($html, 'x-on:click'));
        $this->assertSame(0, substr_count($html, 'x-data'));
        $this->assertStringContainsString('/js/date-input.js', $html, 'the page that prints the hook must load the script that listens to it (P-629: the frame loads it, not the calculator)');
    }

    /**
     * P-348, the other end: a plain listener in public/js. There is no shared text with OPEN_ON_CLICK (an
     * Alpine expression over `$el`); the link is BEHAVIOURAL: a click handler that reacts to an element
     * carrying data-date-input and calls showPicker() on it. A regex is not a browser: this proves the
     * listener is there and wired to the hook, not that Chrome opens the calendar.
     */
    public function test_a_script_in_public_js_opens_the_picker_on_a_click_on_the_hook(): void
    {
        $scripts = [];
        foreach ((new Finder)->files()->in(public_path('js'))->name('*.js') as $file) {
            if (self::opensThePickerOnTheHook($file->getContents())) {
                $scripts[] = $file->getRelativePathname();
            }
        }

        // P-629: ONE script, and it is the storefront's own - not the calculator's. The rule used to sit in
        // `calculator.js`, bound to that form, so the finder of the home page and the cart never had it.
        $this->assertSame(['date-input.js'], $scripts, 'No script in public/js opens the picker on a click on [data-date-input]: the storefront date field lost its click-anywhere rule (P-340, P-348, P-629).');
    }

    /**
     * P-352: the guard looks for the CONTRACT, not for a spelling. The block of a click handler is found by
     * counting parentheses from `addEventListener('click'` to its closing one, so indentation and the form of
     * the callback (`function (e)`, `(e) =>`, `e =>`) do not matter. The two atoms must sit in the SAME handler.
     * Strings and comments are skipped while counting (a bracket or a `showPicker()` inside a comment is not
     * code). Not handled: regex literals holding an unbalanced parenthesis, which public/js does not use.
     *
     * @return bool true when ONE click handler in $js mentions data-date-input and calls .showPicker()
     */
    private static function opensThePickerOnTheHook(string $js): bool
    {
        foreach (self::clickHandlerBodies($js) as $body) {
            if (str_contains($body, 'data-date-input') && str_contains($body, '.showPicker()')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the code (comments removed, strings kept) of every addEventListener('click', ...) call */
    private static function clickHandlerBodies(string $js): array
    {
        $bodies = [];
        $length = strlen($js);
        preg_match_all('/addEventListener\(\s*([\'"])click\1\s*,/', $js, $starts, PREG_OFFSET_CAPTURE);
        foreach ($starts[0] as [$match, $offset]) {
            $i = $offset + strlen($match);
            $depth = 1;
            $body = '';
            while ($i < $length && $depth > 0) {
                $c = $js[$i];
                $next = $js[$i + 1] ?? '';
                if ($c === '/' && $next === '/') {
                    $end = strpos($js, "\n", $i);
                    $i = $end === false ? $length : $end;

                    continue;
                }
                if ($c === '/' && $next === '*') {
                    $end = strpos($js, '*/', $i + 2);
                    $i = $end === false ? $length : $end + 2;

                    continue;
                }
                if ($c === "'" || $c === '"' || $c === '`') {
                    $start = $i++;
                    while ($i < $length && $js[$i] !== $c) {
                        $i += $js[$i] === '\\' ? 2 : 1;
                    }
                    $body .= substr($js, $start, $i - $start + 1);
                    $i++;

                    continue;
                }
                $depth += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
                $body .= $c;
                $i++;
            }
            if ($depth === 0) {
                // P-629: a handler may be passed by NAME - `addEventListener('click', open)` - when the same
                // function answers a second event too, which is exactly what the storefront's date rule does
                // (click and focusin). The contract is unchanged: the atoms must be in the function that the
                // CLICK runs. A name with no declaration in the file resolves to nothing and fails, as it should.
                $named = rtrim(trim($body), ')');
                if (preg_match('/^[A-Za-z_$][\w$]*$/', $named) === 1) {
                    $body = self::functionBody($js, $named) ?? '';
                }
                $bodies[] = $body;
            }
        }

        return $bodies;
    }

    /** The brace-balanced body of `function <name>(…) { … }`, comments skipped as above, or null if there is none. */
    private static function functionBody(string $js, string $name): ?string
    {
        if (preg_match('/function\s+'.preg_quote($name, '/').'\s*\([^)]*\)\s*\{/', $js, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $length = strlen($js);
        $i = $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        $body = '';
        while ($i < $length && $depth > 0) {
            $c = $js[$i];
            $next = $js[$i + 1] ?? '';
            if ($c === '/' && $next === '/') {
                $end = strpos($js, "\n", $i);
                $i = $end === false ? $length : $end;

                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($js, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;

                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $start = $i++;
                while ($i < $length && $js[$i] !== $c) {
                    $i += $js[$i] === '\\' ? 2 : 1;
                }
                $body .= substr($js, $start, $i - $start + 1);
                $i++;

                continue;
            }
            $depth += $c === '{' ? 1 : ($c === '}' ? -1 : 0);
            if ($depth > 0) {
                $body .= $c;
            }
            $i++;
        }

        return $depth === 0 ? $body : null;
    }

    /**
     * P-352: worlds the old regex answered alike. Only those marked false have lost the rule.
     *
     * @return array<string, array{string, bool}>
     */
    public static function clickHandlerShapes(): array
    {
        $body = "var f = event.target;\n        if (f.hasAttribute('data-date-input') && typeof f.showPicker === 'function') {\n            f.showPicker();\n        }\n";

        return [
            'as in calculator.js, 4 spaces, function' => ["(function () {\n    form.addEventListener('click', function (event) {\n        {$body}    });\n})();", true],
            'indented with 2 spaces' => ["(function () {\n  form.addEventListener('click', function (event) {\n    {$body}  });\n})();", true],
            'arrow function with parentheses' => ["form.addEventListener('click', (event) => {\n{$body}});", true],
            'arrow function without parentheses' => ["form.addEventListener(\"click\", event => {\n{$body}});", true],
            'a comment and a string hold brackets' => ["form.addEventListener('click', function (e) {\n // ) ) )\n var s = ')';\n{$body}});", true],
            'listener removed altogether' => ["form.addEventListener('input', calculate);\nform.addEventListener('change', calculate);\n", false],
            'the hook and the call in TWO click handlers' => ["form.addEventListener('click', function (e) {\n e.target.hasAttribute('data-date-input');\n});\nform.addEventListener('click', function (e) {\n e.target.showPicker();\n});\n", false],
            'showPicker only in a comment' => ["form.addEventListener('click', function (e) {\n e.target.hasAttribute('data-date-input'); // .showPicker()\n});\n", false],
            'the call in a listener of another event' => ["form.addEventListener('click', function (e) {\n e.target.hasAttribute('data-date-input');\n});\nform.addEventListener('focus', function (e) {\n e.target.showPicker();\n});\n", false],
            // P-629: the shape the storefront's own script uses - one named function for click and focusin.
            'a named handler the file declares' => ["function open(event) {\n{$body}}\ndocument.addEventListener('click', open);\ndocument.addEventListener('focusin', open);\n", true],
            'a named handler the file does not declare' => ["document.addEventListener('click', open);\n", false],
            'a named handler whose body lacks the hook' => ["function open(event) {\n event.target.showPicker();\n}\ndocument.addEventListener('click', open);\n", false],
        ];
    }

    #[DataProvider('clickHandlerShapes')]
    public function test_the_guard_judges_the_contract_and_not_the_spelling(string $js, bool $seen): void
    {
        $this->assertSame($seen, self::opensThePickerOnTheHook($js));
    }

    public function test_no_php_builds_a_date_input_as_a_text_input_of_type_date(): void
    {
        $found = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            if (preg_match('/->type\(\s*[\'"]date[\'"]\s*\)/', $file->getContents())) {
                $found[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $found, 'Use DatePicker::make(): it carries the click-to-open rule by default. Found in: '.implode(', ', $found));
    }

    public function test_every_date_picker_carries_the_rule_native_or_not(): void
    {
        foreach ([DatePicker::make('a'), DatePicker::make('b')->native(false)] as $picker) {
            $this->assertSame(DateInput::OPEN_ON_CLICK, $picker->getExtraInputAttributes()['x-on:click'] ?? null);
        }
    }

    public function test_the_rule_is_written_once_and_the_orders_module_has_no_copy(): void
    {
        $this->assertSame(DateInput::OPEN_ON_CLICK, OrderFormDates::OPEN_ON_CLICK);

        $copies = [];
        foreach ((new Finder)->files()->in([app_path(), resource_path('views')])->contains('showPicker') as $file) {
            $copies[] = $file->getRelativePathname();
        }
        $this->assertSame(['Support/DateInput.php'], $copies);
    }

    public function test_the_journal_and_the_lost_demand_screens_open_the_calendar_on_both_of_their_dates(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach ([Journal::getUrl() => 2, '/admin/lost-demand' => 2] as $url => $dates) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame($dates, preg_match_all('/<input[^>]*type="date"[^>]*>/', $html, $inputs), $url);
            foreach ($inputs[0] as $tag) {
                $this->assertStringContainsString('x-on:click="'.e(DateInput::OPEN_ON_CLICK).'"', $tag, $url);
            }
        }
    }
}
