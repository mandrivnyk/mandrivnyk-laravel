<?php

namespace Tests\Feature\Support;

use App\Filament\Pages\Journal;
use App\Models\User;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Support\DateInput;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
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
        $this->assertStringContainsString('/js/calculator.js', $html, 'the page that prints the hook must load the script that listens to it');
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
            if (preg_match('/addEventListener\(\s*[\'"]click[\'"]\s*,\s*function\s*\([^)]*\)\s*\{(?<body>.*?)\n\s{4}\}\);/s', $file->getContents(), $m)
                && str_contains($m['body'], 'data-date-input')
                && str_contains($m['body'], '.showPicker()')) {
                $scripts[] = $file->getRelativePathname();
            }
        }

        $this->assertSame(['calculator.js'], $scripts, 'No script in public/js opens the picker on a click on [data-date-input]: the storefront date field lost its click-anywhere rule (P-340, P-348).');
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
