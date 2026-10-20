<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DuskTestCase;

/**
 * P-395, the second debt: P-393 put a seventh tab on the shop settings, the strip slid sideways and cut the
 * first tab, and the owner saw it with his eyes while 4108 tests saw nothing (P-394). Here the page is opened
 * in a real Chrome at the two widths of a desktop admin and the strip is asked what it measures: no sideways
 * scrolling, and the first tab starts no further left than the strip does.
 *
 * Entry is `loginAs()`: Dusk's own route signs the user in, so no password is typed, kept or exists.
 */
class ShopSettingsTabsTest extends DuskTestCase
{
    /** @return array<string, array{int}> */
    public static function widths(): array
    {
        return ['1280 px' => [1280], '1440 px' => [1440]];
    }

    #[DataProvider('widths')]
    public function test_the_tab_strip_does_not_scroll_sideways_and_the_first_tab_is_not_cut(int $width): void
    {
        $user = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($user, $width) {
            $this->viewport($browser, $width, 900);
            $browser->loginAs($user)
                ->visit(ShopSettings::getUrl())
                ->waitFor('.adm-set .fi-tabs .fi-tabs-item');

            [[$scrollWidth, $clientWidth, $stripLeft, $firstLeft, $tabs, $viewport]] = $browser->script(<<<'JS'
                const strip = document.querySelector('.adm-set .fi-tabs');
                const first = strip.querySelector('.fi-tabs-item');
                return [
                    strip.scrollWidth,
                    strip.clientWidth,
                    strip.getBoundingClientRect().left,
                    first.getBoundingClientRect().left,
                    strip.querySelectorAll('.fi-tabs-item').length,
                    window.innerWidth,
                ];
            JS);

            $browser->screenshot("shop-settings-tabs-{$width}");

            $this->assertSame($width, $viewport, 'the window really has the width asked for');
            $this->assertGreaterThanOrEqual(7, $tabs, 'the strip carries the tabs of the page, so the measure is about them');
            $this->assertLessThanOrEqual($clientWidth, $scrollWidth, "the strip scrolls sideways: scrollWidth {$scrollWidth}, clientWidth {$clientWidth}");
            $this->assertGreaterThanOrEqual($stripLeft, $firstLeft, "the first tab is cut: it starts at {$firstLeft}, the strip at {$stripLeft}");
        });
    }
}
