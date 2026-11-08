<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\StockSyncSupplierResource;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-639 (the owner, 08.11): the admin's forms are laid out compactly - no tall empty column beside a short
 * one - and the rule is written down for the screens that come next.
 *
 * THE RULE, as this test enforces it and as `app/Filament/Resources/SentenceCaseResource.php` states it:
 *   - a heavy block (a rich editor, a long textarea, a table) takes the FULL width;
 *   - short blocks pair up in the grid beside each other;
 *   - a tall block FOLDS, so a long form can be put away.
 *
 * Why a browser and not a reading of the schema: how tall a section comes out is the grid's answer at the
 * width of the window, and depends on the fields inside it and on the panel's own stylesheet. The owner's
 * complaint was a measurement - a hole the height of a body - so the guard measures.
 */
class AdminFormsAreCompactTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /**
     * The same probe as the editor of the blog uses: the columns of the grid, without the sections that
     * span the whole form - one of those starts at the left edge too, and counting it as a column turns a
     * dense layout into a «hole» the height of its own content.
     */
    private const COLUMNS = <<<'JS'
        const sections = [...document.querySelectorAll('form section')]
            .map(s => {
                const r = s.getBoundingClientRect();
                const heading = s.querySelector('h3, h2');
                return {name: heading ? heading.textContent.trim() : '', left: Math.round(r.left), width: Math.round(r.width), bottom: Math.round(r.bottom), height: Math.round(r.height)};
            })
            .filter(s => s.height > 0);
        // `fi-collapsible` is the class Filament puts on a section that folds (Section.php: 'fi-collapsible'
        // => $isCollapsible). The alpine state `isCollapsed` is on EVERY section, collapsible or not, so it
        // says nothing - that was the first thing tried here.
        // A form with no sections at all - the unit of the fleet is one - has nothing to lay out badly.
        if (sections.length === 0) { return [{columns: [], hole: 0, sections: [], tallAndFixed: []}]; }
        const widest = Math.max(...sections.map(s => s.width));
        const inTheGrid = sections.filter(s => s.width < widest - 1);
        const lefts = [...new Set(inTheGrid.map(s => s.left))].sort((a, b) => a - b);
        const columns = lefts.map(l => Math.max(...inTheGrid.filter(s => s.left === l).map(s => s.bottom)));
        return [{
            sections: sections.map(s => s.name + ' ' + s.height + (s.width < widest - 1 ? '' : ' (на всю ширину)')),
            columns: columns,
            hole: columns.length < 2 ? 0 : Math.max(...columns) - Math.min(...columns),
            tallAndFixed: [...document.querySelectorAll('form section')]
                .filter(s => s.getBoundingClientRect().height > 600 && ! s.classList.contains('fi-collapsible'))
                .map(s => (s.querySelector('h3, h2')?.textContent || '?').trim() + ' ' + Math.round(s.getBoundingClientRect().height)),
        }];
    JS;

    public function test_no_admin_form_leaves_a_hole_under_its_shorter_column(): void
    {
        $page = StaticPage::create(['is_published' => true, 'sort' => 0, 'legacy_id' => 900]);
        $page->translations()->create(['locale' => 'uk', 'slug' => 'p639/', 'name' => 'Правила', 'title' => 'SEO', 'description' => 'Опис', 'content' => str_repeat('<p>Довгий текст сторінки.</p>', 20), 'legacy_id' => 901]);
        $page->translations()->create(['locale' => 'ru', 'slug' => 'p639-ru/', 'name' => 'Правила', 'title' => 'SEO', 'description' => null, 'content' => str_repeat('<p>Длинный текст.</p>', 20), 'legacy_id' => 902]);

        $category = $this->category('p639-cat', uk: 'Прокат наметів');
        $product = $this->product('p639-prod', uk: 'Намет двомісний');
        // P-107: a unit exists only for a model tracked unit by unit; a counted one has a capacity instead.
        $product->update(['tracks_units' => true]);
        $location = Location::create(['code' => 'p639', 'name' => 'Склад', 'role' => LocationRole::Storage, 'address' => 'м. Буча', 'is_active' => true]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'P639-1',
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        $supplier = StockSyncSupplier::create([
            'code' => 'p639', 'name' => 'Постачальник', 'source_type' => 'folder', 'skip_rows' => 1,
            'column_map' => ['match' => 'barcode', 'match_target' => 'scanbarcode', 'barcode' => 0, 'name' => 1, 'price' => 2, 'quantity' => 3, 'quantity_mode' => 'number'],
            'brands' => ['Постачальник'], 'zero_missing' => false,
        ]);
        $user = User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);

        // Every screen whose record a fixture can make cheaply. The order's own form is the one left out:
        // its fixture is a whole chain of bookings, and its ten sections already take the full width.
        $screens = [
            'текстова сторінка' => StaticPageResource::getUrl('edit', ['record' => $page->getKey()]),
            'категорія' => CatalogueCategoryResource::getUrl('edit', ['record' => $category->getKey()]),
            'товар' => CatalogueProductResource::getUrl('edit', ['record' => $product->getKey()]),
            'одиниця парку' => FleetUnitResource::getUrl('edit', ['record' => $unit->getKey()]),
            'постачальник' => StockSyncSupplierResource::getUrl('edit', ['record' => $supplier->getKey()]),
        ];

        $this->browse(function (Browser $browser) use ($user, $screens) {
            $this->viewport($browser, 1600, 1100);
            $browser->loginAs($user);

            foreach ($screens as $name => $url) {
                $browser->visit($url);
                $browser->pause(900);
                // Not `waitFor('form')`: Filament's panel carries a hidden form of its own, and Dusk waits
                // for a VISIBLE element, so the wait timed out on a page that was fully drawn.
                $here = $browser->script('return [location.pathname + " :: forms=" + document.querySelectorAll("form").length + " :: sections=" + document.querySelectorAll("form section").length];')[0][0];
                fwrite(STDERR, "P-639 at {$name}: {$here}".PHP_EOL);
                [$seen] = $browser->script(self::COLUMNS)[0];
                fwrite(STDERR, "\nP-639 {$name}: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");
                $browser->screenshot('p639-'.str_replace(' ', '-', $name).'-1600');

                $this->assertLessThan(250, $seen['hole'], "{$name}: the columns end together - no empty place under the shorter one");
                // The owner's addendum of 08.11: a section taller than a window has to fold, so a long form
                // can be put away. 600 px is about where a block stops fitting beside the rest of the page.
                $this->assertSame([], $seen['tallAndFixed'], "{$name}: every section taller than 600 px folds");
            }
        });
    }
}
