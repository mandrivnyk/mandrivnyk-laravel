<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Etl\KnownFilterOrder;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesFilterableCategory;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-460: the filter of a category in a real Chrome. tests/Feature/Sites/CategoryFilterTest proves WHAT it keeps and says in the head
 * of a narrowed address; what only a browser can show is that the form a visitor opens, fills and sends really narrows the list he
 * sees, and how much of a phone's first screen it takes.
 *
 * The category is the tents' nine characteristics in the RAW legacy sequence of `shop_category.filter` of category 40, with the Ukrainian
 * names the dev database carries (measured 2026-10-25). That is a fixture of the GENERAL order, not of what production prints for category
 * 40: there «Кількість входів» stands before «Кількість місць», because P-460 (the owner's decision of 25.10) exchanges 94 and 96 - named in
 * {@see KnownFilterOrder::swaps()}, applied by the importer into `catalogue_category_filter.sort`. This fixture carries no `legacy_id`, so no
 * swap reaches it. Six tents; "two seats, light" - the owner's own check - leaves two.
 */
class CategoryFilterTest extends DuskTestCase
{
    use CreatesFilterableCategory;
    use CreatesStorefrontRecords;

    /** The tents' raw legacy list (legacy ids 120,55,94,96,95,97,98,119,2), before the 94<->96 swap of P-460 that category 40 carries on production. */
    private const NINE = ['Клас палатки', 'Вага', 'Кількість місць', 'Кількість входів', 'Каркас (дуги)', 'Водостійкість тента', 'Водостійкість дна', 'Захисна спідниця', 'Бренд'];

    private function at8000(string $path): string
    {
        return 'http://'.config('sites.prokat.host').':8000'.$path;
    }

    private function tents(): void
    {
        $category = $this->category('p460-tents', uk: 'Прокат наметів');
        $choice = fn (string $code, string $name, array $values) => [$this->characteristic($category, $code, AttributeValueType::Varchar, $name), $values];
        $class = $choice('klass_palatki', 'Клас палатки', ['Легка', 'Туристична']);
        $weight = $this->characteristic($category, 'ves', AttributeValueType::DimensionWeight, 'Вага', unit: 'kg', selectable: false);
        $seats = $choice('vmestitelnost_chelovek', 'Кількість місць', ['2', '3']);
        $entrances = $choice('kolichestvo_vkhodov', 'Кількість входів', ['1', '2']);
        $frame = $choice('karkas_dugi_', 'Каркас (дуги)', ['Склопластик', 'Алюміній']);
        $roof = $choice('vodostoykost_tenta', 'Водостійкість тента', ['3000 мм', '5000 мм']);
        $floor = $choice('vodostoykost_dna', 'Водостійкість дна', ['5000 мм', '8000 мм']);
        $skirt = $this->characteristic($category, 'zashchitnaya_yubka', AttributeValueType::Boolean, 'Захисна спідниця', selectable: false);
        $brand = $choice('brand', 'Бренд', ['Terra', 'Tramp']);
        [$yes, $no] = $this->yesNo($skirt);

        // product => [class, kg, seats, skirt]: seats 2 and light: t1, t2; of them under 2.5 kg: t1 only.
        $sheet = [
            't1' => [0, 2.0, 0, true], 't2' => [0, 3.1, 0, false], 't3' => [1, 2.4, 0, true],
            't4' => [0, 1.9, 1, true], 't5' => [1, 4.8, 1, false], 't6' => [1, 5.5, 1, true],
        ];
        $n = 0;
        foreach ($sheet as $slug => [$classKey, $kg, $seatKey, $hasSkirt]) {
            $product = $this->product("p460-{$slug}", uk: "Намет {$slug}");
            $category->products()->attach($product->id, ['sort' => $n++]);
            foreach ([$class, $seats, $entrances, $frame, $roof, $floor, $brand] as [$attribute, $values]) {
                $key = $attribute === $class[0] ? $classKey : ($attribute === $seats[0] ? $seatKey : $n % 2);
                $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => $values[$key]], ['sort' => 0]);
                $this->give($product, $attribute, $option);
            }
            $this->give($product, $weight, $this->option($weight, "{$kg} kg", $kg));
            $this->give($product, $skirt, CatalogueAttributeValueOption::find($hasSkirt ? $yes : $no));
        }
    }

    private const READ = <<<'JS'
        const rect = e => e ? e.getBoundingClientRect() : null;
        const summary = document.querySelector('details.filter > summary');
        const form = document.querySelector('form.filter-form');
        return [{
            products: document.querySelectorAll('ul.products > li').length,
            names: [...document.querySelectorAll('ul.products > li > a')].map(a => a.getAttribute('href')),
            legends: [...document.querySelectorAll('fieldset.filter-group > legend')].map(l => l.textContent.trim()),
            open: document.querySelector('details.filter').open,
            summaryTop: Math.round(rect(summary).top + window.scrollY),
            summaryHeight: Math.round(rect(summary).height),
            summaryInFrame: Math.round(rect(summary).top),
            listInFrame: document.querySelector('ul.products > li') ? Math.round(rect(document.querySelector('ul.products > li')).top) : null,
            scrollY: Math.round(window.scrollY),
            formHeight: form && form.offsetParent !== null ? Math.round(rect(form).height) : 0,
            viewport: window.innerHeight,
            scroll: document.documentElement.scrollWidth,
            robots: document.querySelector('meta[name=robots]') ? document.querySelector('meta[name=robots]').content : null,
            canonical: document.querySelector('link[rel=canonical]').href,
            url: location.pathname + location.search,
            none: document.querySelector('.filter-none') ? document.querySelector('.filter-none').textContent.trim() : null,
        }];
    JS;

    public function test_the_nine_groups_of_the_tents_open_pick_two_seats_and_light_and_the_list_shrinks_from_six_to_two_then_to_one_then_to_none(): void
    {
        $this->tents();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);

            $browser->visit($this->at8000('/category/p460-tents/'))->assertPresent('details.filter');
            $before = $browser->script(self::READ)[0][0];
            $this->assertSame(6, $before['products']);
            $this->assertFalse($before['open'], 'closed until it is wanted');
            $this->assertNull($before['robots'], 'the base address is indexable');

            $browser->click('details.filter > summary')->pause(100);
            $opened = $browser->script(self::READ)[0][0];
            $this->assertTrue($opened['open']);
            $this->assertSame(self::NINE, $opened['legends'], 'the tents\' nine parameters, in the raw legacy order - category 40 on production has 94<->96 swapped (P-460)');
            $browser->screenshot('p460-filter-open-1280');

            $seatsTwo = $browser->script("return document.querySelector('input[name=\"vmestitelnost_chelovek[]\"]').closest('label').textContent.trim()")[0];
            $this->assertSame('2', $seatsTwo);
            $browser->click('input[name="vmestitelnost_chelovek[]"]')
                ->click('input[name="klass_palatki[]"]')
                ->pressClearOfTheBar(__('sites.filter.apply'))->waitUntil('document.querySelectorAll("ul.products > li").length < 6');
            $after = $browser->script(self::READ)[0][0];
            $browser->screenshot('p460-filter-two-seats-light-1280');

            $this->assertSame(2, $after['products'], 'two seats and light: t1 and t2');
            $this->assertSame(['/product/p460-t1/', '/product/p460-t2/'], $after['names']);
            $this->assertSame('noindex,follow', $after['robots']);
            $this->assertSame($this->at8000('/category/p460-tents/'), $after['canonical'], 'the canonical is the base category');
            $this->assertStringStartsWith('/category/p460-tents/?', $after['url']);
            // P-560: closed after "Show", and the page stands on the bar of the filter with the head of the list in the frame.
            $this->assertFalse($after['open'], 'P-560: after "Show" the filter is closed');
            // A result this short cannot scroll the bar to the very top of a 900 px window (the page ends first), so here only "in the frame"; the phone test below
            // measures the scroll itself.
            $this->assertGreaterThanOrEqual(0, $after['summaryInFrame']);
            $this->assertLessThan($after['viewport'], $after['summaryInFrame'], 'the bar of the filter is in the frame');
            $this->assertNotNull($after['listInFrame']);
            $this->assertLessThan($after['viewport'], $after['listInFrame'], 'the head of the list is in the frame');
            $this->assertStringNotContainsString('#', $after['url'], 'the address is not touched');
            $browser->click('details.filter > summary')->pause(100);
            $this->assertTrue($browser->script("return document.querySelector('input[name=\"vmestitelnost_chelovek[]\"]').checked")[0], 'opened by hand, what was picked is ticked');
            $browser->click('details.filter > summary')->pause(100);

            $browser->click('details.filter > summary')->pause(100)->type('ves[max]', '2,5')->pressClearOfTheBar(__('sites.filter.apply'))->waitUntil('document.querySelectorAll("ul.products > li").length < 2');
            $this->assertSame(['/product/p460-t1/'], $browser->script(self::READ)[0][0]['names'], 'a decimal comma narrows to the 2.0 kg tent');

            $browser->click('details.filter > summary')->pause(100)->type('ves[min]', '100')->pressClearOfTheBar(__('sites.filter.apply'))->waitFor('.filter-none');
            $none = $browser->script(self::READ)[0][0];
            $browser->screenshot('p460-filter-nothing-1280');
            $this->assertSame(0, $none['products']);
            $this->assertStringStartsWith('За вибраними параметрами нічого не знайдено.', $none['none']);
            $this->assertFalse($none['open'], 'P-560: closed here too; the sentence and the way back are in the page');

            $browser->clickLink('скиньте фільтр')->waitUntil('document.querySelectorAll("ul.products > li").length === 6');
            $this->assertSame('/category/p460-tents/', $browser->script(self::READ)[0][0]['url']);

            // The legend of a group is a language of the page: the Russian one prints the Russian words of the form.
            $browser->visit($this->at8000('/ru/category/p460-tents/'))->assertPresent('details.filter');
            $this->assertSame('Фильтр', trim($browser->script("return document.querySelector('details.filter > summary').textContent")[0]));
        });
    }

    public function test_on_a_phone_the_closed_filter_is_one_line_and_the_opened_one_is_used_by_scrolling_not_sideways(): void
    {
        $this->tents();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);

            $browser->visit($this->at8000('/category/p460-tents/'))->assertPresent('details.filter');
            $closed = $browser->script(self::READ)[0][0];
            $browser->screenshot('p460-filter-closed-375');

            // P-620: the solar page is longer, so at 375 px the closed bar of the filter lands under the fixed
            // bottom bar (P-589) when the browser scrolls it into view - and Chrome refuses a click the bar
            // would receive. `clickClearOfTheBar` is this project's own answer to that, already used below for
            // the submit; the claim is unchanged, only where the page stands while it is pressed.
            $browser->clickClearOfTheBar('details.filter > summary')->pause(100);
            $opened = $browser->script(self::READ)[0][0];
            $browser->screenshot('p460-filter-open-375');

            $browser->click('input[name="vmestitelnost_chelovek[]"]')
                ->click('input[name="klass_palatki[]"]')
                ->pressClearOfTheBar(__('sites.filter.apply'))->waitUntil('document.querySelectorAll("ul.products > li").length < 6');
            $after = $browser->script(self::READ)[0][0];

            fwrite(STDERR, sprintf(
                "\nP-460 at 375 px: closed, the filter is %d px high, its top at %d px of a %d px window; opened, its form is %d px high; products %d -> %d; page width %d\n",
                $closed['summaryHeight'], $closed['summaryTop'], $closed['viewport'], $opened['formHeight'], $closed['products'], $after['products'], $opened['scroll'],
            ));

            $this->assertSame(6, $closed['products']);
            $this->assertSame(self::NINE, $opened['legends']);
            $this->assertLessThanOrEqual(40, $closed['summaryHeight'], 'closed it is one line');
            $this->assertLessThanOrEqual(375, $opened['scroll'], 'opened it does not slide the page sideways');
            $this->assertSame(2, $after['products']);
            $this->assertLessThanOrEqual(375, $after['scroll']);
            $browser->screenshot('p560-after-show-375');
            $this->assertFalse($after['open']);
            $this->assertGreaterThan(0, $after['scrollY']);
            $this->assertLessThan(120, $after['summaryInFrame']);
            $this->assertLessThan($after['viewport'], $after['listInFrame'], 'on a phone too the head of the list is in the frame');
        });
    }
}
