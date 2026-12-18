<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\ShopTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Attributes\Url;
use Livewire\Livewire;
use ReflectionProperty;
use Tests\TestCase;

/**
 * P-141: the "Month" field shows the month the board shows, and the address stays clean.
 *
 * The defect lived in the gap between a static value attribute (right in the first server render)
 * and a wire:model on an empty property (which blanks the picker after hydration). The HTTP tests
 * read the markup; the Livewire tests read the state. Neither alone sees the gap.
 */
class BoardMonthFieldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function now(): string
    {
        // P-141: the field shows the month the BOARD shows, and the board counts "today" in the shop's zone
        // (ShopTime, Europe/Kyiv) - not app UTC. Between 22:00 and 24:00 UTC on a month's last day the two
        // zones straddle the boundary, so the expectation must use the same clock as OccupancyBoard::monthStart().
        return ShopTime::today()->format('Y-m');
    }

    private function input(string $html): string
    {
        preg_match('/<input[^>]*type="month"[^>]*>/', $html, $m);

        return $m[0] ?? '';
    }

    public function test_a_fresh_page_fills_the_field_and_nothing_empties_it_after_hydration(): void
    {
        $input = $this->input($this->get(OccupancyBoard::getUrl())->assertOk()->getContent());

        $this->assertStringContainsString('value="'.$this->now().'"', $input);
        $this->assertStringNotContainsString('wire:model', $input, 'a wire:model on the empty property blanks the picker after hydration');
        $this->assertStringContainsString('wire:change="$set(\'month\', $event.target.value)"', $input, 'picking a month must still reach the property');
    }

    public function test_the_field_follows_the_month_in_the_address(): void
    {
        $input = $this->input($this->get(OccupancyBoard::getUrl(['month' => '2026-08']))->getContent());

        $this->assertStringContainsString('value="2026-08"', $input);
    }

    public function test_the_address_stays_clean_on_the_default_view_and_after_today(): void
    {
        $page = Livewire::test(OccupancyBoard::class);
        $page->assertSet('month', '');

        $url = new ReflectionProperty(OccupancyBoard::class, 'month');
        $attr = $url->getAttributes(Url::class)[0]->newInstance();
        $this->assertSame('', $attr->except, 'the URL omits month only while the property equals this');

        $this->assertStringNotContainsString('month=', $page->instance()->monthUrl(null));
        $page->set('month', '2026-08')->assertSet('month', '2026-08');
        $this->assertStringNotContainsString('month=', Livewire::test(OccupancyBoard::class)->instance()->monthUrl(null));
    }

    public function test_choosing_another_month_still_moves_the_board(): void
    {
        $page = Livewire::test(OccupancyBoard::class)
            ->call('$set', 'month', '2026-03')
            ->assertSeeHtml('value="2026-03"')
            ->assertSeeHtml('>березень 2026<');

        $this->assertSame('2026-03', $page->instance()->monthStart()->format('Y-m'));
    }

    public function test_arrows_and_the_label_are_unchanged(): void
    {
        $page = Livewire::test(OccupancyBoard::class)->set('month', '2026-10');

        $this->assertStringContainsString('month=2026-09', $page->instance()->monthUrl(-1));
        $this->assertStringContainsString('month=2026-11', $page->instance()->monthUrl(1));
        $page->assertSeeHtml('>жовтень 2026<');
    }
}
