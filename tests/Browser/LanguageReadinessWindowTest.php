<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-675 (ADR 0041): the «Мовна готовність» window with four languages in it, in a real Chrome.
 *
 * What the PHP tests cannot say: the window got two more columns and a second table, and the modal
 * has a fixed width. A table wider than its box does not fail anything - it scrolls, or it pushes
 * the numbers off the right edge, and either way the screen is read wrong. P-674 found exactly that
 * on the tab strip of the product, by eye, after every test was green.
 *
 * Measured here, not looked at: the widest table against the box that holds it.
 */
class LanguageReadinessWindowTest extends DuskTestCase
{
    public function test_the_window_holds_four_languages_without_spilling_out_of_its_box(): void
    {
        $user = User::factory()->fullAccess()->create();
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'tents-readiness']);
        $category->translations()->create(['locale' => 'uk', 'name' => 'Прокат наметів і тентів']);

        foreach (['a', 'b', 'c'] as $i => $slug) {
            $product = CatalogueProduct::create([
                'catalogue_category_id' => $category->id,
                'slug' => 'readiness-'.$slug,
                'sort' => 1,
                'is_published' => true,
                'is_rentable' => true,
                'tracks_units' => true,
                'fleet_capacity' => null,
                'servicing_days' => 1,
                'min_rental_days' => 1,
                'deposit_amount' => 0,
            ]);
            $product->translations()->create(['locale' => 'uk', 'name' => 'Намет '.$slug]);
            if ($i === 0) {
                $product->translations()->create(['locale' => 'de', 'name' => 'Zelt '.$slug]);
            }
        }

        $this->browse(function (Browser $browser) use ($user) {
            $browser->resize(1400, 1100);
            $browser->loginAs($user);
            $browser->visit(CatalogueProductResource::getUrl('index'));
            $browser->pause(1200);

            $browser->press('Мовна готовність');
            $browser->pause(1200);

            foreach (['Українська', 'Русский', 'Deutsch', 'English'] as $endonym) {
                $browser->assertSee($endonym);
            }
            $browser->assertSee('Назви опублікованих товарів по розділах');
            $browser->assertSee('1 з 3');

            $browser->screenshot('p675-1-readiness');

            // The tables against the element that holds them: a table wider than its box is a table
            // read wrong. `scrollWidth > clientWidth` on the box is the same thing a scrollbar says.
            $spill = $browser->script(<<<'JS'
                const box = document.querySelector('[data-language-readiness]');
                if (!box) { return ['no window']; }
                const out = [];
                if (box.scrollWidth > box.clientWidth + 1) {
                    out.push('the window itself: ' + box.scrollWidth + ' > ' + box.clientWidth);
                }
                box.querySelectorAll('table').forEach((t, i) => {
                    const room = t.parentElement.clientWidth;
                    if (t.scrollWidth > room + 1) {
                        out.push('table ' + i + ': ' + t.scrollWidth + ' > ' + room);
                    }
                });
                return out;
            JS)[0];

            $this->assertSame([], $spill, 'something in the window is wider than the box that holds it');
        });
    }
}
