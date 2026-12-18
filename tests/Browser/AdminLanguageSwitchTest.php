<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-672 (ADR 0041): the language switch in the user menu, driven in a real Chrome.
 *
 * The PHP tests of this card already prove the write and the rendered language. What only a browser
 * can say is that the switch is REACHABLE: the items sit inside Filament's user-menu dropdown, which
 * is drawn by Alpine on a click, and an item whose label the eye never finds is not a switch. Dusk
 * opens the menu, clicks a language, and reads the chrome that comes back.
 *
 * The round trip matters too: the action redirects, so the page the person was on is re-rendered by
 * the server. A Livewire update alone would leave the rest of the page in the old language, and this
 * is the test that would notice.
 */
class AdminLanguageSwitchTest extends DuskTestCase
{
    /**
     * P-673: the navigation's word for the products screen, per language - the one our own
     * `lang/admin/<code>.json` holds. Spelled here on purpose: a test that asked `__()` for it would
     * agree with any answer, including a wrong one.
     *
     * @var array<string, string>
     */
    private const OUR_WORD_FOR_PRODUCTS = ['uk' => 'Товари', 'en' => 'Products', 'de' => 'Produkte'];

    public function test_the_user_menu_switches_the_panel_between_three_languages(): void
    {
        $user = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($user) {
            $browser->resize(1400, 1000);
            $browser->loginAs($user);
            $browser->visit(CatalogueProductResource::getUrl('index'));
            $browser->pause(900);

            // Ukrainian first - what the panel had before this card, and what a user who never chose gets.
            $browser->assertSourceHas('lang="uk"');
            $browser->assertSee(self::OUR_WORD_FOR_PRODUCTS['uk']);
            $browser->screenshot('p672-1-uk');

            foreach ([['English', 'en'], ['Deutsch', 'de'], ['Українська', 'uk']] as [$label, $code]) {
                $browser->click('.fi-user-menu-trigger');
                $browser->waitFor('[data-language="'.$code.'"]');
                $browser->assertSeeIn('[data-language="'.$code.'"]', $label);
                $browser->screenshot('p672-menu-'.$code);
                $browser->click('[data-language="'.$code.'"]');
                $browser->pause(1500);

                $browser->assertSourceHas('lang="'.$code.'"');
                $this->assertSame($code, $user->fresh()->locale, "the choice {$code} is on the row");
                $browser->screenshot('p672-2-'.$code);

                // P-673: and OUR OWN words follow the switch, not just the chrome. The navigation's
                // word for this very screen is the shortest proof: it comes from
                // `CatalogueProductResource::getNavigationLabel()`, through `lang/admin/<code>.json`.
                // A screenshot would show it; this reads it, so a silent return to Ukrainian reddens.
                $browser->assertSee(self::OUR_WORD_FOR_PRODUCTS[$code]);
            }

            // Back where it started, by the same road: the switch is not one-way.
            $browser->assertSourceHas('lang="uk"');
        });
    }
}
