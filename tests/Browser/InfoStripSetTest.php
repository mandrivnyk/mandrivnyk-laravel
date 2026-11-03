<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Content\Models\StaticPage;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-597: the owner's own walk, in a real browser - «Текстові сторінки», one switch, then the storefront.
 *
 * What a PHP test cannot answer is whether the switch is THERE and reachable: a Filament form is built at runtime,
 * and a field that never rendered passes every assertion made about the model behind it.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class InfoStripSetTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function page(int $legacyId, string $slug, string $name, bool $inStrip, int $sort): StaticPage
    {
        $page = StaticPage::create(['legacy_id' => $legacyId, 'is_published' => true, 'in_info_strip' => $inStrip, 'sort' => $sort]);
        $page->translations()->create(['locale' => 'uk', 'slug' => $slug, 'name' => $name, 'title' => '', 'content' => '<p>текст</p>']);

        return $page;
    }

    public function test_the_owner_switches_a_page_into_the_strip_and_the_storefront_has_it_in_both_places(): void
    {
        $this->page(1, 'kontakti/', 'Контакти', true, 1);
        $outside = $this->page(999, 'orenda-velosipediv/', 'Оренда велосипедів', false, 2);
        $admin = User::factory()->fullAccess()->create();

        $this->browse(function (Browser $browser) use ($admin, $outside) {
            $this->viewport($browser, 1400, 950);

            // Before: the page exists and is published, and neither place links to it.
            $browser->visit($this->origin().'/favourites/');
            $seen = $browser->driver->executeScript(<<<'JS'
                const strip = document.querySelector('.info-strip').innerHTML;
                const footer = document.querySelector('body > footer').innerHTML;
                return [{strip: strip.includes('/orenda-velosipediv/'), footer: footer.includes('/orenda-velosipediv/')}];
            JS)[0];
            $this->assertFalse($seen['strip']);
            $this->assertFalse($seen['footer']);

            // The owner's walk: the page in «Текстові сторінки», one checkbox, save.
            $browser->loginAs($admin)->visit($this->origin().'/admin/static-pages/'.$outside->getKey().'/edit')->pause(900);
            $browser->assertSee('Показувати у смужці інфо-лінків і у футері');
            $box = $browser->driver->executeScript(<<<'JS'
                const label = [].find.call(document.querySelectorAll('label'), l => l.textContent.includes('Показувати у смужці'));
                const input = label ? (label.querySelector('input') || document.getElementById(label.getAttribute('for'))) : null;
                if (input) { input.scrollIntoView({block: 'center'}); }
                return [{found: !!input, checked: input ? input.checked : null, id: input ? input.id : null}];
            JS)[0];
            $this->assertTrue($box['found'], 'the switch is on the form, not only in the model');
            $this->assertFalse($box['checked'], 'and it arrives showing the state the page is in');

            // Clicked by id through the DOM, not by a CSS selector: Filament's id is `form.in_info_strip`, and the
            // dot in it reads as a class in a selector («#form.in_info_strip» finds nothing).
            $browser->script('document.getElementById('.json_encode($box['id']).').click();');
            $browser->pause(200);
            $browser->press('Зберегти')->pause(1200);

            $browser->screenshot('p597-admin-switch');

            // After: the storefront has it ABOVE the header and in the footer, with no deploy between.
            $browser->visit($this->origin().'/favourites/')->pause(300);
            $after = $browser->driver->executeScript(<<<'JS'
                const strip = document.querySelector('.info-strip');
                const footer = document.querySelector('body > footer');
                return [{
                    strip: strip.innerHTML.includes('/orenda-velosipediv/'),
                    footer: footer.innerHTML.includes('/orenda-velosipediv/'),
                    text: strip.textContent.replace(/\s+/g, ' ').trim(),
                }];
            JS)[0];

            $this->assertTrue($after['strip'], 'the strip above the header has it');
            $this->assertTrue($after['footer'], 'and so does the footer - one set, two places');
            $this->assertStringContainsString('Оренда велосипедів', $after['text'], 'under the page\'s own name');

            $browser->screenshot('p597-strip-after');
        });
    }
}
