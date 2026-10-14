<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Journal;
use App\Models\User;
use App\Modules\Orders\Filament\OrderFormDates;
use App\Support\Admin\DateInput;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P-280 (third time after P-154): the calendar of a date field opens from a click anywhere in the field
 * only if the field carries {@see DateInput::OPEN_ON_CLICK}. The rule lives in one place for the whole
 * panel; this is the guard that a new date field cannot go around it.
 */
class DateInputRuleTest extends TestCase
{
    use RefreshDatabase;

    private const COMPONENT = 'resources/views/components/admin/date-input.blade.php';

    public function test_no_view_writes_a_date_input_by_hand_except_the_one_component(): void
    {
        $found = [];
        foreach ((new Finder)->files()->in(base_path('resources/views'))->name('*.blade.php') as $file) {
            $relative = 'resources/views/'.$file->getRelativePathname();
            if ($relative === self::COMPONENT) {
                continue;
            }
            if (preg_match('/type\s*=\s*["\']\s*date|[\'"]type[\'"]\s*=>\s*[\'"]date/i', $file->getContents())) {
                $found[] = $relative;
            }
        }

        $this->assertSame([], $found, 'A date input in a view must be <x-admin.date-input>, which carries the click-to-open rule (P-280). Raw type="date" in: '.implode(', ', $found));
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
