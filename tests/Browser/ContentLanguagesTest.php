<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-674 (ADR 0041): the four language tabs of a product, driven in a real Chrome.
 *
 * The PHP tests already prove the save and the row. What only a browser says is that the tabs are
 * REACHABLE: a tab is drawn by Alpine and its fields exist in the DOM from the start, so a tab that
 * never becomes visible would still pass every test that reads the state. Here the German tab is
 * clicked, the name typed into the field that is then on the screen, and saved.
 */
class ContentLanguagesTest extends DuskTestCase
{
    public function test_a_german_name_is_typed_into_the_product_and_saved(): void
    {
        $user = User::factory()->fullAccess()->create();
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'tents-de']);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'tent-de',
            'sort' => 1,
            'is_published' => true,
            'is_rentable' => true,
            'tracks_units' => true,
            'fleet_capacity' => null,
            'servicing_days' => 1,
            'min_rental_days' => 1,
            'deposit_amount' => 0,
        ]);
        $product->translations()->create(['locale' => 'uk', 'name' => 'Намет']);

        $this->browse(function (Browser $browser) use ($user, $product) {
            $browser->resize(1400, 1100);
            $browser->loginAs($user);
            $browser->visit(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]));
            $browser->pause(1200);

            // All four languages are offered by name, and the one with no row says so.
            foreach (['Українська', 'Русский', 'Deutsch', 'English'] as $endonym) {
                $browser->assertSee($endonym);
            }

            $browser->screenshot('p674-1-tabs');
            // A Filament tab is a BUTTON, not a link - `clickLink` dies on `undefined.click` (P-672 paid
            // for this once already).
            $browser->press('Deutsch');
            $browser->pause(400);
            // Filament names the input `data.translations.de.name`; the dots make it a CSS attribute
            // selector rather than a bare name.
            $browser->type('input[id$="translations.de.name"]', 'Zelt Alfa');
            $browser->screenshot('p674-2-de-typed');

            $browser->press('Зберегти');
            $browser->pause(1800);
            $browser->screenshot('p674-3-saved');
        });

        $product->refresh()->load('translations');

        $this->assertSame('Zelt Alfa', $product->translations->firstWhere('locale', 'de')?->name);
        $this->assertSame('Намет', $product->translations->firstWhere('locale', 'uk')?->name, 'the Ukrainian name is untouched');
    }
}
