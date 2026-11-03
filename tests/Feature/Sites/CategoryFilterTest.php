<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesFilterableCategory;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-460: the filter of a category page, through real HTTP requests. The rule that matters most is the search-engine one: an address
 * with a filter in it is a twin of the base category and must say so (200, noindex,follow, canonical and hreflang of the base).
 */
class CategoryFilterTest extends TestCase
{
    use CreatesFilterableCategory;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private CatalogueCategory $category;

    /** @var array<string, CatalogueProduct> */
    private array $products = [];

    /** @var array<string, CatalogueAttributeValueOption> */
    private array $options = [];

    private int $yes;

    protected function setUp(): void
    {
        parent::setUp();

        // Four tents. brand: Alfa(a, b), Beta(c, d); skirt: yes(a, c), no(b), nothing(d); weight kg: a 2.5, b 3, c 5.25, d 0.7.
        $this->category = $this->category('tents', uk: 'Намети');
        $brand = $this->characteristic($this->category, 'brand', AttributeValueType::Varchar, 'Бренд ');
        $skirt = $this->characteristic($this->category, 'skirt', AttributeValueType::Boolean, 'Спідниця', selectable: false);
        $weight = $this->characteristic($this->category, 'ves', AttributeValueType::DimensionWeight, 'Вага', unit: 'kg', selectable: false);
        // The list's order is the pivot's `sort`, not the order the rows were made in: the weight goes first.
        $this->category->filters()->updateExistingPivot($weight->id, ['sort' => 0]);
        $this->category->filters()->updateExistingPivot($brand->id, ['sort' => 1]);
        $this->category->filters()->updateExistingPivot($skirt->id, ['sort' => 2]);
        [$this->yes, $no] = $this->yesNo($skirt);

        $this->options['alfa'] = $this->option($brand, 'Alfa', uk: 'Альфа');
        $this->options['beta'] = $this->option($brand, 'Beta');

        $grams = fn (string $text, float $kg) => $this->option($weight, $text, $kg);
        $sheet = ['a' => ['alfa', true, $grams('2.5 kg', 2.5)], 'b' => ['alfa', false, $grams('3 kg', 3.0)], 'c' => ['beta', true, $grams('5250 g', 5.25)], 'd' => ['beta', null, $grams('700 g', 0.7)]];
        $n = 0;
        foreach ($sheet as $slug => [$brandKey, $hasSkirt, $weightOption]) {
            $product = $this->product("tent-{$slug}");
            $this->category->products()->attach($product->id, ['sort' => $n++]);
            $this->products[$slug] = $product;
            $this->give($product, $brand, $this->options[$brandKey]);
            $this->give($product, $weight, $weightOption);
            if ($hasSkirt !== null) {
                $this->give($product, $skirt, CatalogueAttributeValueOption::find($hasSkirt ? $this->yes : $no));
            }
        }
    }

    /** @return list<string> the slugs of the products the page lists, in order */
    private function listed(string $html): array
    {
        preg_match('~<ul class="products">(.*?)</ul>~s', $html, $block);
        preg_match_all('~<li[^>]*>\s*<a href="(?:/ru)?/product/([^"/]+)/"~', $block[1] ?? '', $m);

        return $m[1];
    }

    public function test_the_form_lists_the_characteristics_of_the_list_in_its_order_with_only_the_values_the_products_have(): void
    {
        $html = $this->get($this->at('/category/tents/'))->assertOk()->getContent();

        preg_match_all('~<fieldset class="filter-group" data-filter="([^"]+)">\s*<legend>([^<]*)</legend>~', $html, $groups);
        $this->assertSame(['ves', 'brand', 'skirt'], $groups[1]);
        $this->assertSame(['Вага', 'Бренд', 'Спідниця'], $groups[2], 'the name is trimmed, in the visitor\'s language');

        $this->assertStringContainsString('<form class="filter-form" method="get" action="/category/tents/" data-filter-form>', $html);
        $this->assertStringContainsString('Альфа', $html, 'a value is shown in the visitor\'s language');
        $this->assertStringContainsString('placeholder="0.7"', $html);
        $this->assertStringContainsString('placeholder="5.25"', $html);
        $this->assertStringContainsString('name="skirt" value="1"', $html);
        $this->assertStringContainsString('name="skirt" value="0"', $html);
        $this->assertSame(['tent-a', 'tent-b', 'tent-c', 'tent-d'], $this->listed($html));
        $this->assertMatchesRegularExpression('~<details class="filter ct-filter" id="filter">~', $html, 'closed until something is picked');
        $this->assertStringNotContainsString('data-filter-applied', $html);
        $this->assertStringNotContainsString('category-filter.js', $html, 'the script is only printed for a narrowed page');
    }

    public function test_a_category_without_a_filter_list_has_no_filter(): void
    {
        $other = $this->category('plain');
        $other->products()->attach($this->products['a']->id, ['sort' => 0]);

        $html = $this->get($this->at('/category/plain/'))->assertOk()->getContent();

        $this->assertStringNotContainsString('class="filter ct-filter"', $html);
        $this->assertStringNotContainsString('filter-form', $html);
    }

    public function test_a_characteristic_with_one_value_is_not_offered_and_a_value_nobody_has_is_not_listed(): void
    {
        $solo = $this->characteristic($this->category, 'solo', AttributeValueType::Varchar, 'Одне');
        $only = $this->option($solo, 'Тільки');
        $this->give($this->products['a'], $solo, $only);
        $this->give($this->products['b'], $solo, $only);
        $this->option($solo, 'Нічий');
        $unused = $this->characteristic($this->category, 'unused', AttributeValueType::Varchar, 'Порожня');
        $this->option($unused, 'Ніде');

        $html = $this->get($this->at('/category/tents/'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-filter="solo"', $html);
        $this->assertStringNotContainsString('data-filter="unused"', $html);
        $this->assertStringNotContainsString('Нічий', $html);
    }

    public function test_ticked_values_of_one_characteristic_are_or_and_different_characteristics_are_and(): void
    {
        $alfa = $this->options['alfa']->id;
        $beta = $this->options['beta']->id;

        $this->assertSame(['tent-a', 'tent-b'], $this->listed($this->get($this->at("/category/tents/?brand[]={$alfa}"))->assertOk()->getContent()));
        $this->assertSame(['tent-a', 'tent-b', 'tent-c', 'tent-d'], $this->listed($this->get($this->at("/category/tents/?brand[]={$alfa}&brand[]={$beta}"))->getContent()));
        $this->assertSame(['tent-a'], $this->listed($this->get($this->at("/category/tents/?brand[]={$alfa}&skirt=1"))->getContent()));
        $this->assertSame(['tent-b'], $this->listed($this->get($this->at("/category/tents/?brand[]={$alfa}&skirt=0"))->getContent()));
        $this->assertSame(['tent-a', 'tent-b', 'tent-c', 'tent-d'], $this->listed($this->get($this->at('/category/tents/?skirt='))->getContent()), '"any" is no filter');
    }

    public function test_a_range_is_inclusive_takes_a_decimal_comma_and_keeps_the_order_of_the_list(): void
    {
        $this->assertSame(['tent-a', 'tent-d'], $this->listed($this->get($this->at('/category/tents/?ves[max]=2,5'))->getContent()), 'a comma is a point; 2.5 is inside');
        $this->assertSame(['tent-b', 'tent-c'], $this->listed($this->get($this->at('/category/tents/?ves[min]=3&ves[max]=5.25'))->getContent()));
        $this->assertSame(['tent-c'], $this->listed($this->get($this->at('/category/tents/?ves[min]=4'))->getContent()));
        $this->assertSame(['tent-a', 'tent-b', 'tent-c', 'tent-d'], $this->listed($this->get($this->at('/category/tents/?ves[min]=abc&ves[max]='))->getContent()), 'not a number is no bound');
    }

    public function test_a_value_a_variant_carries_counts_for_the_product(): void
    {
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $this->products['d']->id, 'condition' => 'new', 'price' => null, 'is_available' => true, 'sort' => 0,
        ]);
        $this->give($this->products['d'], $this->options['alfa']->attribute, $this->options['alfa'], $variant->id);

        $alfa = $this->options['alfa']->id;
        $this->assertSame(['tent-a', 'tent-b', 'tent-d'], $this->listed($this->get($this->at("/category/tents/?brand[]={$alfa}"))->getContent()));
    }

    public function test_the_picked_values_are_marked_and_the_filter_is_closed_with_the_count_in_its_bar(): void
    {
        $alfa = $this->options['alfa']->id;

        $html = $this->get($this->at("/category/tents/?brand[]={$alfa}&skirt=1&ves[min]=2"))->assertOk()->getContent();

        // P-560 (owner, 2026-10-29): after "Show" the filter is CLOSED, so that the result is on the screen; before, P-460 opened it.
        $this->assertStringContainsString('<details class="filter ct-filter" id="filter" data-filter-applied>', $html);
        $this->assertDoesNotMatchRegularExpression('~<details class="filter ct-filter"[^>]*\sopen[\s>]~', $html);
        $this->assertMatchesRegularExpression('~<summary>Фільтр <span class="filter-picked">вибрано: 3</span></summary>~', $html);
        $this->assertMatchesRegularExpression('~value="'.$alfa.'"\s+checked~', $html);
        $this->assertMatchesRegularExpression('~name="skirt" value="1"\s+checked~', $html);
        $this->assertStringContainsString('name="ves[min]" value="2"', $html);
        $this->assertStringContainsString('вибрано: 3', $html);
    }

    public function test_a_narrowed_page_works_without_the_script_and_the_address_is_not_touched(): void
    {
        $alfa = $this->options['alfa']->id;

        $html = $this->get($this->at("/category/tents/?brand[]={$alfa}"))->assertOk()->getContent();

        // Without a script the page is whole: the closed filter, the result below it, the form behind the bar. The script only scrolls, and is deferred.
        $this->assertSame(['tent-a', 'tent-b'], $this->listed($html));
        $this->assertStringContainsString('<form class="filter-form" method="get" action="/category/tents/" data-filter-form>', $html);
        $this->assertStringContainsString('<script src="/js/category-filter.js?v=', $html);
        $this->assertMatchesRegularExpression('~<script src="/js/category-filter\.js[^"]*" defer></script>~', $html);
        $this->assertStringNotContainsString('#filter', $html, 'the address carries no fragment');
        $this->assertStringNotContainsString('it narrows on the server', explode('<main>', $html)[1] ?? $html, 'the Blade comment does not leak into the page');
        $this->assertFileExists(public_path('js/category-filter.js'));
    }

    public function test_the_script_scrolls_by_a_marker_and_does_not_touch_the_address(): void
    {
        $js = file_get_contents(public_path('js/category-filter.js'));

        $this->assertStringContainsString('details.filter[data-filter-applied]', $js);
        $this->assertStringContainsString('scrollIntoView', $js);
        $this->assertStringNotContainsString('location', $js, 'no hash, no history');
        $this->assertStringNotContainsString('history.', $js);
    }

    public function test_a_filtered_address_is_noindex_follow_with_the_base_category_as_canonical_and_hreflang_and_still_answers_200(): void
    {
        $alfa = $this->options['alfa']->id;

        foreach (['/category/tents/' => 'uk', '/ru/category/tents/' => 'ru'] as $path => $lang) {
            $html = $this->get($this->at($path."?brand[]={$alfa}&ves[max]=3&skirt=1"))->assertOk()->getContent();

            $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);
            $this->assertStringContainsString('<link rel="canonical" href="'.$this->at($path).'">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="uk" href="'.$this->at('/category/tents/').'">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="ru" href="'.$this->at('/ru/category/tents/').'">', $html);
            $this->assertStringNotContainsString('brand%5B', explode('</head>', $html)[0], 'no filter parameter in the head');
            $this->assertStringNotContainsString('brand[', explode('</head>', $html)[0]);
        }

        $base = $this->get($this->at('/category/tents/'))->getContent();
        $this->assertStringNotContainsString('noindex', $base, 'the base address stays indexable');
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/category/tents/').'">', $base);
    }

    public function test_page_two_of_a_filtered_list_has_the_base_category_as_canonical_not_its_own_page(): void
    {
        config(['sites.prokat.per_page' => 2]);
        $alfa = $this->options['alfa']->id;
        $beta = $this->options['beta']->id;

        // Three products pass (a, b, c, d minus nothing): every brand ticked, two to a page, so a second page exists.
        $html = $this->get($this->at("/category/tents/?brand[]={$alfa}&brand[]={$beta}&page=2"))->assertOk()->getContent();

        $this->assertSame(['tent-c', 'tent-d'], $this->listed($html));
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/category/tents/').'">', $html);
        $this->assertStringNotContainsString('?page=2">', explode('</head>', $html)[0], 'neither the canonical nor an hreflang carries the page of a filtered list');
        $this->assertStringContainsString('href="/category/tents/?brand%5B0%5D='.$alfa.'&amp;brand%5B1%5D='.$beta.'"', $html, 'the page links keep the filter');

        // An unfiltered second page is still its own indexable address (P-305).
        $plain = $this->get($this->at('/category/tents/?page=2'))->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/category/tents/?page=2').'">', $plain);
        $this->assertStringNotContainsString('noindex', $plain);
    }

    public function test_nothing_left_is_said_in_words_with_the_way_back_and_the_filter_closed(): void
    {
        $html = $this->get($this->at('/category/tents/?ves[min]=100'))->assertOk()->getContent();

        $this->assertStringContainsString('За вибраними параметрами нічого не знайдено.', $html);
        $this->assertStringContainsString('<a href="/category/tents/">скиньте фільтр</a>', $html);
        // P-560: closed here too - the sentence and the way back stand in the page; the bar says "picked 1".
        $this->assertStringContainsString('<details class="filter ct-filter" id="filter" data-filter-applied>', $html);
        $this->assertSame([], $this->listed($html));
        $this->assertStringNotContainsString('У цій категорії ще немає товарів', $html);

        $ru = $this->get($this->at('/ru/category/tents/?ves[min]=100'))->assertOk()->getContent();
        $this->assertStringContainsString('По выбранным параметрам ничего не найдено.', $ru);
        $this->assertStringContainsString('<a href="/ru/category/tents/">сбросьте фильтр</a>', $ru);
    }

    public function test_a_parameter_that_names_nothing_real_filters_nothing_and_does_not_break_the_page(): void
    {
        foreach (['?brand[]=999999', '?brand=x', '?brand[a][b]=1', '?ves=3', '?ves[min][]=1', '?nope=1', '?skirt=7', '?brand[]='] as $query) {
            $html = $this->get($this->at('/category/tents/'.$query))->assertOk()->getContent();

            $this->assertSame(['tent-a', 'tent-b', 'tent-c', 'tent-d'], $this->listed($html), $query);
            $this->assertStringNotContainsString('<details class="filter ct-filter" id="filter" data-filter-applied>', $html, $query);
            $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html, 'any query but a bare page is noindex: '.$query);
        }
    }

    public function test_a_narrowed_page_does_not_repeat_the_text_of_the_whole_category(): void
    {
        $this->category->translations()->where('locale', 'uk')->update(['description' => '<p>Опис усієї категорії</p>']);
        $this->assertStringContainsString('Опис усієї категорії', $this->get($this->at('/category/tents/'))->getContent());

        $html = $this->get($this->at('/category/tents/?skirt=1'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Опис усієї категорії', $html);
    }

    public function test_a_narrowed_page_does_not_print_the_theme_text_blocks_or_the_rate_table_of_the_whole_category(): void
    {
        $this->category->update(['legacy_id' => 40]);
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $this->products['a']->update(['catalogue_category_id' => $this->category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->products['a']->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        foreach (range(1, 14) as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        $intro = 'Прокат наметів у Києві для походу, кемпінгу та Карпат';

        $base = $this->get($this->at('/category/tents/'))->assertOk()->getContent();
        $this->assertStringContainsString($intro, $base, 'the fixture really makes both appear on the base page');
        $this->assertStringContainsString('rental-price-table', $base);

        $narrowed = $this->get($this->at('/category/tents/?skirt=1'))->assertOk()->getContent();

        $this->assertStringNotContainsString($intro, $narrowed);
        $this->assertStringNotContainsString('rental-price-table', $narrowed);
    }
}
