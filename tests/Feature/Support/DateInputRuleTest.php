<?php

namespace Tests\Feature\Support;

use App\Filament\Pages\Journal;
use App\Models\User;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Support\Admin\DateInput;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-280 (third time after P-154), widened by P-340: every date field in the project, in the panel and on
 * the storefront, opens its calendar from a click anywhere in the field, which it does only if it carries
 * {@see DateInput::OPEN_ON_CLICK}. The rule is written once; this guard scans the whole `resources/views`
 * and `app` trees, so a new date field cannot go around it.
 *
 * Two components may write `type="date"`: <x-admin.date-input> (panel) and <x-storefront.date-input>
 * (storefront, no Filament wrapper because the storefront does not load the admin CSS). Being on that list
 * proves nothing by itself: the guard RENDERS both and demands the rule on a real date input.
 */
class DateInputRuleTest extends TestCase
{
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

    public function test_both_components_render_a_real_date_input_carrying_the_rule(): void
    {
        foreach (['admin' => '<x-admin.date-input name="d" />', 'storefront' => '<x-storefront.date-input name="d" />'] as $which => $markup) {
            $html = Blade::render($markup);
            $this->assertSame(1, preg_match_all('/<input[^>]*type="date"[^>]*>/', $html, $inputs), $which);
            $this->assertStringContainsString('x-on:click="'.e(DateInput::OPEN_ON_CLICK).'"', $inputs[0][0], $which);
            $this->assertStringContainsString('name="d"', $inputs[0][0], $which);
        }
        $this->assertStringNotContainsString('fi-', Blade::render('<x-storefront.date-input name="d" />'), 'the storefront does not load the admin CSS');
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
        $this->assertSame(['Support/Admin/DateInput.php'], $copies);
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
