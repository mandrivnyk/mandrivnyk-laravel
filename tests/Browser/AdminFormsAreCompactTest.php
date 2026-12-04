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
     * The columns of the grid, and the empty places in them.
     *
     * «Full width» is measured against the FORM, not against the widest section (P-656, 04.12). The old
     * reading - widest section wins - has a blind spot that hid this very screen for a month: when EVERY
     * section is half the form, nothing is wider than the widest, the grid comes out empty, and a page
     * built of two columns reports «no columns and no hole». The supplier's screen is exactly that page.
     *
     * Two numbers come back. `hole` is where the two columns END - what P-639 asked for. `gap` is the
     * biggest EMPTY RUN inside a column: a section whose neighbour on the other side is three times taller
     * leaves one, and that is the hole a person actually looks at. The normal gutter between two sections
     * is 24 px, so anything of that order is not a gap at all.
     *
     * What this probe still cannot see, said plainly: a neighbour that is NOT a `<section>`. The product's
     * form puts its two languages in a Tabs block, so beside «Основне» the probe reads emptiness and the
     * page is full. That is why the thresholds are 250 px and not 24 - the numbers measured on 04.12 across
     * six screens are 0, 152, 177, 177, 213 and 213, and a screen with a real hole was at 612 and 1172.
     */
    private const COLUMNS = <<<'JS'
        // The width to call «full» is the width the sections SPAN BETWEEN THEM - leftmost edge to rightmost.
        // Two readings were tried first and both lied. `document.querySelector('form')` gives the panel's own
        // HIDDEN form, which comes first in the document and measures 0 px, so everything counted as full
        // width; the section's parent element is the grid CELL Filament wraps it in, which the section fills
        // exactly, so everything counted as full width again.
        const sections = [...document.querySelectorAll('form section')]
            .map(s => {
                const r = s.getBoundingClientRect();
                const heading = s.querySelector('h3, h2');
                return {name: heading ? heading.textContent.trim() : '', left: Math.round(r.left), width: Math.round(r.width), top: Math.round(r.top), bottom: Math.round(r.bottom), height: Math.round(r.height)};
            })
            .filter(s => s.height > 0);
        // `fi-collapsible` is the class Filament puts on a section that folds (Section.php: 'fi-collapsible'
        // => $isCollapsible). The alpine state `isCollapsed` is on EVERY section, collapsible or not, so it
        // says nothing - that was the first thing tried here.
        // A form with no sections at all - the unit of the fleet is one - has nothing to lay out badly.
        if (sections.length === 0) { return [{columns: [], hole: 0, gap: 0, gaps: [], sections: [], tallAndFixed: []}]; }
        const span = Math.max(...sections.map(s => s.left + s.width)) - Math.min(...sections.map(s => s.left));
        const full = s => s.width > span - 8;
        const inTheGrid = sections.filter(s => ! full(s));
        const lefts = [...new Set(inTheGrid.map(s => s.left))].sort((a, b) => a - b);
        const columns = lefts.map(l => Math.max(...inTheGrid.filter(s => s.left === l).map(s => s.bottom)));
        // The empty runs: between two sections of one column, and under the last section of the shorter one.
        const floor = columns.length < 2 ? 0 : Math.max(...columns);
        const gaps = [];
        for (const l of lefts) {
            const column = inTheGrid.filter(s => s.left === l).sort((a, b) => a.top - b.top);
            for (let i = 1; i < column.length; i++) {
                gaps.push({under: column[i - 1].name, px: column[i].top - column[i - 1].bottom});
            }
            gaps.push({under: column[column.length - 1].name, px: floor - column[column.length - 1].bottom});
        }
        return [{
            span: span,
            sections: sections.map(s => s.name + ' ' + s.top + '+' + s.height + (full(s) ? ' (на всю ширину)' : '')),
            columns: columns,
            hole: columns.length < 2 ? 0 : Math.max(...columns) - Math.min(...columns),
            gap: gaps.length === 0 ? 0 : Math.max(...gaps.map(g => g.px)),
            gaps: gaps.filter(g => g.px > 100).map(g => g.under + ' ' + g.px),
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
        // P-656 (the owner, 04.12): the supplier whose source is a URL behind a login FORM - the shape the
        // owner was looking at (id 2). It matters which shape the fixture carries: with `source_type: folder`
        // the «Джерело файлу залишків» section holds two fields, and with this one it holds ten, because
        // every one of them is `visible()` on the source and the kind of entrance. The P-639 guard was green
        // on the folder shape while the screen the owner opened had a hole the height of a body under
        // «Аркуш» - the fixture, not the rule, was what passed.
        $supplier = StockSyncSupplier::create([
            'code' => 'p639', 'name' => 'Постачальник', 'source_type' => 'url', 'skip_rows' => 1,
            'source_url' => 'https://example.test/p639/rest.xlsx',
            'auth_type' => 'form', 'auth_login' => 'p639-login', 'auth_password' => 'p639-not-a-real-secret',
            'auth_url' => 'https://example.test/p639/login',
            'auth_extra' => ['login_field' => 'login', 'password_field' => 'password', 'link_pattern' => 'p639-rest'],
            'media_url' => 'https://example.test/p639/media.xml',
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
            // P-656 asks for Create as well: it is the SAME schema with a record that does not exist yet, so
            // every `visible()` answers differently and the grid comes out another shape.
            'новий постачальник' => StockSyncSupplierResource::getUrl('create'),
        ];

        $found = [];

        $this->browse(function (Browser $browser) use ($user, $screens, &$found) {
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
                $found[$name] = $seen;
            }

            // Every screen is measured BEFORE anything is asserted: one red screen used to end the run, and
            // the numbers of the screens after it were never printed (P-656 wanted all six at once).
            foreach ($found as $name => $seen) {
                $this->assertLessThan(250, $seen['hole'], "{$name}: the columns end together - no empty place under the shorter one");
                // P-656 (04.12): and no empty run INSIDE a column either. The supplier's screen ended its two
                // columns 612 px apart and carried 1172 px of nothing under «Аркуш»; the hole a person
                // complains about is usually this one, in the middle, not the one at the foot.
                $this->assertLessThan(250, $seen['gap'], "{$name}: no empty run inside a column - biggest here: ".implode(', ', $seen['gaps']));
                // The owner's addendum of 08.11: a section taller than a window has to fold, so a long form
                // can be put away. 600 px is about where a block stops fitting beside the rest of the page.
                $this->assertSame([], $seen['tallAndFixed'], "{$name}: every section taller than 600 px folds");
            }
        });
    }
}
