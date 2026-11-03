<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\CardPrices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-307: the rental price table under a category's list. The twelve checks of legacy's
 * `tests/server/seo-rental-price-table.php` are the list of requirements; two of them are about
 * legacy's own files (a duplicated component, the cache key `price-table-version-5`) and are not
 * ported. Every test is a real HTTP request.
 */
class RentalPriceTableTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private int $sort = 0;

    /**
     * A published, rentable product whose canonical category is `$category`, with a tariff of the
     * given tiers (day => price; default 1..7 at 100..700 and 8..14 at 9000+day).
     *
     * @param  array<int, int|string>|null  $tiers
     */
    private function priced(CatalogueCategory $category, string $slug, ?array $tiers = null, array $flags = [], ?int $sort = null): CatalogueProduct
    {
        $product = $this->product($slug, uk: "Назва {$slug}", ru: "Название {$slug}");
        $category->products()->attach($product->id, ['sort' => $sort ?? $this->sort++]);
        $product->update(['catalogue_category_id' => $category->id] + $flags);

        if ($tiers === null) {
            $tiers = [];
            foreach (range(1, 7) as $day) {
                $tiers[$day] = $day * 100;
            }
            foreach (range(8, 14) as $day) {
                $tiers[$day] = 9000 + $day;
            }
        }

        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        foreach ($tiers as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function many(CatalogueCategory $category, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->priced($category, sprintf('%s-m%02d', $category->slug, $i));
        }
    }

    private function table(string $html): string
    {
        preg_match('~<section class="rental-price-table">.*?</section>~s', $html, $m);

        return isset($m[0]) ? preg_replace('~>\s+<~', '><', $m[0]) : '';
    }

    public function test_the_table_stands_after_the_list_and_the_description_and_only_on_the_first_page(): void
    {
        config(['sites.prokat.per_page' => 2]);
        $category = $this->category('big');
        $category->translations()->where('locale', 'uk')->update(['description' => '<p>Опис категорії</p>']);
        $this->many($category, 5);

        $first = $this->get($this->at('/category/big/'))->assertOk()->getContent();
        $this->assertNotSame('', $this->table($first));
        $this->assertGreaterThan(strpos($first, '<ul class="pagination">'), strpos($first, 'rental-price-table"'));
        $this->assertGreaterThan(strpos($first, 'Опис категорії'), strpos($first, 'rental-price-table"'));
        $this->assertGreaterThan(strpos($first, '<ul class="products">'), strpos($first, 'rental-price-table"'));

        // legacy `$seo_is_first_category_page`: no `page` or page 1
        $this->assertNotSame('', $this->table($this->get($this->at('/category/big/?page=1'))->getContent()));
        foreach (['/category/big/?page=2', '/category/big/?page=3', '/ru/category/big/?page=2'] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $this->assertSame('', $this->table($html), $path);
            $this->assertStringNotContainsString('rental-price-table', $html, $path);
        }
    }

    public function test_a_row_holds_days_one_to_seven_and_never_more(): void
    {
        $category = $this->category('days');
        $this->many($category, 5);

        $table = $this->table($this->get($this->at('/category/days/'))->getContent());

        preg_match('~<thead>(.*?)</thead>~s', $table, $head);
        $this->assertSame(9, substr_count($head[1], '<th'), 'name + seven days + deposit');
        $this->assertStringContainsString('colspan="9"', $table);

        preg_match_all('~<tr><th scope="row">.*?</tr>~s', $table, $rows);
        $this->assertCount(5, $rows[0]);
        foreach ($rows[0] as $row) {
            $this->assertSame(8, substr_count($row, '<td>'), 'seven days and the deposit');
            foreach (range(1, 7) as $day) {
                $this->assertStringContainsString('<td>'.($day * 100).' грн</td>', $row);
            }
        }
        // The data has days 8 to 14 at 9008..9014 and 55 for each day after: none is shown.
        foreach (range(8, 14) as $day) {
            $this->assertStringNotContainsString((string) (9000 + $day), $table);
        }
        $this->assertStringNotContainsString('за 8 ', $table);
    }

    /**
     * P-562: a phone shows the name and the days 2, 5, 7. The other columns are hidden by the stylesheet's narrow-screen block
     * (cells of a row: 1 name, 2-8 days 1..7, 9 deposit), and every one of them stays in the server's answer.
     */
    public function test_a_phone_hides_columns_by_style_only_and_the_server_still_sends_all_of_them(): void
    {
        $category = $this->category('phone');
        $this->many($category, 5);
        $table = $this->table($this->get($this->at('/category/phone/'))->getContent());

        preg_match('~<thead>(.*?)</thead>~s', $table, $head);
        foreach (trans('sites.price_table.days', [], 'uk') as $label) {
            $this->assertStringContainsString($label, $head[1]);
        }
        $this->assertStringContainsString('за 2 доби*', $head[1], 'the weekend asterisk stays on a column that a phone shows');
        $this->assertDoesNotMatchRegularExpression('~<(th|td)[^>]*(hidden|display:\s*none)~', $table);

        $css = (string) file_get_contents(base_path('public/css/storefront.css'));
        preg_match('~@media all and \(max-width: 767px\) \{(.*?)\n\}~s', $css, $narrow);
        preg_match_all('~tr > :nth-child\((\d+)\)~', $narrow[1], $hidden);
        $this->assertSame([2, 4, 5, 7, 9], array_map('intval', $hidden[1]));
        $this->assertStringContainsString('{ display: none; }', $narrow[1]);
        $this->assertStringNotContainsString('rental-price-table__table tr > :nth-child', substr($css, 0, (int) strpos($css, '@media all and (max-width: 767px)')), 'nothing is hidden outside the narrow block');
    }

    public function test_the_header_repeats_every_eight_products_and_not_at_the_end(): void
    {
        // [products, header rows in all]: one on top, one before the 9th, 17th...; none at the end
        // (P-391: legacy has no `$output .= $tableHead`; shopProkat.plugin.php:1031-1033 is the only repeat)
        foreach ([[5, 1], [8, 1], [9, 2], [16, 2], [17, 3], [20, 3]] as [$products, $heads]) {
            $category = $this->category("heads-{$products}");
            $this->many($category, $products);

            $table = $this->table($this->get($this->at("/category/heads-{$products}/"))->getContent());

            $this->assertSame($heads, substr_count($table, 'rental-price-table__repeat-head'), "{$products} products");
            $this->assertSame($products, substr_count($table, '<th scope="row">'));
        }

        // The header is repeated *before* the 9th product, not after the 8th and not at the end only.
        $table = $this->table($this->get($this->at('/category/heads-9/'))->getContent());
        $before = strpos($table, 'rental-price-table__repeat-head', strpos($table, '<tbody>'));
        $this->assertStringContainsString('heads-9-m08', substr($table, 0, $before));
        $this->assertStringNotContainsString('heads-9-m09', substr($table, 0, $before));
    }

    public function test_the_title_the_header_and_the_day_labels_are_in_both_languages(): void
    {
        $category = $this->category('lang');
        $this->many($category, 5);

        $uk = $this->table($this->get($this->at('/category/lang/'))->getContent());
        $ru = $this->table($this->get($this->at('/ru/category/lang/'))->getContent());

        foreach (['Ціни оренди спорядження у Києві', 'за 1 день, грн', 'за 2 доби*', 'за 7 діб', 'Найменування', 'Розкрити таблицю', 'Згорнути таблицю', '* Вікенд: отримання у п’ятницю та повернення у понеділок рахується як 2 доби.', 'Назва lang-m01'] as $text) {
            $this->assertStringContainsString($text, $uk);
        }
        foreach (['Цены аренды снаряжения в Киеве', 'за 2 дня*', 'за 7 дней', 'Наименование', 'Развернуть таблицу', 'Свернуть таблицу', '* Уикенд: получение в пятницу и возврат в понедельник считаются как 2 суток.', 'Название lang-m01'] as $text) {
            $this->assertStringContainsString($text, $ru);
        }
        $this->assertStringNotContainsString('Цены аренды', $uk);
        $this->assertStringNotContainsString('Ціни оренди', $ru);
        $this->assertStringContainsString('href="/ru/product/lang-m01/"', $ru);
    }

    public function test_it_folds_by_markup_alone_and_reads_in_full_without_javascript(): void
    {
        $category = $this->category('fold');
        $this->many($category, 5);

        $html = $this->get($this->at('/category/fold/'))->getContent();
        $table = $this->table($html);

        // A checkbox before the box and a label for it: the fold needs no script.
        $this->assertMatchesRegularExpression('~<input type="checkbox" id="rental-price-table-fold"[^>]*>\s*<div class="rental-price-table__scroll is-collapsed">~', $table);
        $this->assertStringContainsString('<label for="rental-price-table-fold" class="rental-price-table__toggle">', $table);
        // P-325: the rule that unfolds it moved from a <style> in the page to the storefront stylesheet, byte for byte.
        $this->assertStringContainsString('<link rel="stylesheet" href="/css/storefront.css?v=', $html);
        $this->assertStringContainsString('.rental-price-table__fold:checked ~ .rental-price-table__scroll.is-collapsed { max-height: none; }', (string) file_get_contents(base_path('public/css/storefront.css')));
        // Nothing hides the table: no script anywhere, no `hidden`, no display:none on the box. (P-315: the
        // page now carries structured data, which is a data block the browser never runs; every OTHER
        // script is still forbidden, so the pattern lets only `application/ld+json` through.)
        // P-589 put one script in the frame (the bottom bar), so «no script on the page» is no longer the way to
        // say this. The claim is unchanged and is now said of the TABLE, where it belongs - plus the page's own list
        // of scripts, pinned, so a script for the fold could not arrive unnoticed.
        $this->assertDoesNotMatchRegularExpression('~<script(?![^>]*type="application/ld\+json")~', $table);
        preg_match_all('~<script src="/js/([a-z-]+)\.js~', $html, $scripts);
        // P-620: the category page wears the owner's SOLAR theme now. Its side catalogue is `<details>` and
        // needs no script at all, so `side-catalogue.js` is gone; `category-nav.js` arrived with the theme
        // and drives the menu and the two disclosures - NOT this table, which still folds by markup alone.
        $this->assertSame(['bottom-bar', 'guest-lists', 'category-nav'], $scripts[1], 'nothing scripted touches the table');
        $this->assertDoesNotMatchRegularExpression('~<(table|div class="rental-price-table__scroll)[^>]*(hidden|display:\s*none)~', $table);
        $this->assertSame(5, substr_count($table, '<th scope="row">'), 'every row is in the markup');
    }

    public function test_the_toggle_appears_only_above_the_minimum_and_the_table_only_at_the_minimum(): void
    {
        foreach ([3 => false, 4 => false, 5 => true] as $products => $toggle) {
            $category = $this->category("min-{$products}");
            $this->many($category, $products);

            $table = $this->table($this->get($this->at("/category/min-{$products}/"))->getContent());

            if ($products < 4) {
                $this->assertSame('', $table, "{$products} products: no table");

                continue;
            }
            $this->assertNotSame('', $table);
            $this->assertSame($toggle, str_contains($table, 'rental-price-table__toggle"'), "{$products} products");
            $this->assertSame($toggle, str_contains($table, 'is-collapsed'));
        }
    }

    public function test_the_root_category_named_by_the_settings_has_no_table(): void
    {
        $root = $this->category('prokat-turisticheskogo-snaryazheniya-Kiev');
        $this->many($root, 6);
        $this->assertSame('', $this->table($this->get($this->at('/category/prokat-turisticheskogo-snaryazheniya-Kiev/'))->getContent()));

        config(['sites.prokat.price_table.excluded_categories' => []]);
        $this->assertNotSame('', $this->table($this->get($this->at('/category/prokat-turisticheskogo-snaryazheniya-Kiev/'))->getContent()));
    }

    /**
     * P-407: the blocks follow `price_table_order`, whatever the alphabet, the ids or `sort` say. The
     * category itself stays first even with the largest value; a child without a value stands after
     * every child that has one, and equal values break by id.
     *
     * @return list<string> slugs of the category blocks, top to bottom
     */
    private function blocks(string $path): array
    {
        $table = $this->table($this->get($this->at($path))->getContent());
        preg_match_all('~<h3><a href="/(?:ru/)?category/([^"/]+)/"~', $table, $headings);

        return $headings[1];
    }

    public function test_the_blocks_follow_the_price_table_order_of_the_categories(): void
    {
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $category = $this->category('ord');
        $category->update(['price_table_order' => 900]);
        $names = ['ord-b' => 20, 'ord-a' => 10, 'ord-c' => 30, 'ord-none' => null, 'ord-tie' => 20];
        foreach ($names as $slug => $order) {
            $child = $this->category($slug);
            $child->update(['parent_id' => $category->id, 'price_table_order' => $order, 'sort' => 7]);
            $this->priced($child, $slug.'-p');
        }
        $this->priced($category, 'ord-own');

        // own first, then by value; the tie (20) by id (ord-b was made before ord-tie); no value last
        $this->assertSame(['ord', 'ord-a', 'ord-b', 'ord-tie', 'ord-c', 'ord-none'], $this->blocks('/category/ord/'));
        $this->assertSame(['ord', 'ord-a', 'ord-b', 'ord-tie', 'ord-c', 'ord-none'], $this->blocks('/ru/category/ord/'));

        // swapping the values swaps the blocks on the page
        CatalogueCategory::where('slug', 'ord-a')->update(['price_table_order' => 40]);
        CatalogueCategory::where('slug', 'ord-c')->update(['price_table_order' => 5]);
        $this->assertSame(['ord', 'ord-c', 'ord-b', 'ord-tie', 'ord-a', 'ord-none'], $this->blocks('/category/ord/'));

        // the value of a category with no value, once set, moves it
        CatalogueCategory::where('slug', 'ord-none')->update(['price_table_order' => 1]);
        $this->assertSame(['ord', 'ord-none', 'ord-c', 'ord-b', 'ord-tie', 'ord-a'], $this->blocks('/category/ord/'));
    }

    public function test_the_category_itself_stays_first_whatever_its_own_value(): void
    {
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $category = $this->category('own');
        $category->update(['price_table_order' => 500]);
        $child = $this->category('own-kid');
        $child->update(['parent_id' => $category->id, 'price_table_order' => 1]);
        $this->priced($category, 'own-p');
        $this->priced($child, 'kid-p');

        $this->assertSame(['own', 'own-kid'], $this->blocks('/category/own/'));
    }

    public function test_who_is_in_the_table(): void
    {
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $category = $this->category('who');
        $child = $this->category('who-child');
        $child->update(['parent_id' => $category->id, 'sort' => 1]);
        $grandchild = $this->category('who-grandchild');
        $grandchild->update(['parent_id' => $child->id]);
        $closedChild = $this->category('prokat-ledorubov-Kiev');
        $closedChild->update(['parent_id' => $category->id]);
        $other = $this->category('who-other');

        $this->priced($category, 'own-b', sort: 5);
        $this->priced($category, 'own-a', sort: 1);
        $this->priced($child, 'kid');
        $this->priced($grandchild, 'grandkid');
        $this->priced($closedChild, 'closed-kid');
        $this->priced($category, 'unpublished', flags: ['is_published' => false]);
        $this->priced($category, 'not-rentable', flags: ['is_rentable' => false]);
        $this->priced($category, 'no-tiers', tiers: []);
        $this->priced($category, 'zero-day-one', tiers: [1 => 0, 2 => 200]);
        // linked to the category, but its own category is another one: not in this table
        $linked = $this->priced($other, 'linked-only');
        $category->products()->attach($linked->id, ['sort' => 0]);
        $bare = $this->product('no-tariff');
        $category->products()->attach($bare->id, ['sort' => 0]);
        $bare->update(['catalogue_category_id' => $category->id]);

        $table = $this->table($this->get($this->at('/category/who/'))->getContent());

        preg_match_all('~<th scope="row"><a href="/product/([^"/]+)/"~', $table, $slugs);
        $this->assertSame(['own-a', 'own-b', 'kid'], $slugs[1], 'the category first, then its direct child; each in link order');
        preg_match_all('~<h3><a href="/category/([^"/]+)/"~', $table, $headings);
        $this->assertSame(['who', 'who-child'], $headings[1]);
        $this->assertStringContainsString('Категорія who-child', $table);
    }

    public function test_a_tariff_with_no_tier_for_some_day_prints_a_dash_and_prices_are_whole_hryvnias(): void
    {
        $category = $this->category('dash');
        $this->many($category, 3);
        $this->priced($category, 'odd', tiers: [1 => '1234.50', 2 => 2000, 4 => 3999]);

        $table = $this->table($this->get($this->at('/category/dash/'))->getContent());

        preg_match('~<tr><th scope="row"><a href="/product/odd/".*?</tr>~s', $table, $row);
        $this->assertStringContainsString('<td>1 235 грн</td><td>2 000 грн</td><td>—</td><td>3 999 грн</td><td>—</td>', $row[0]);
        $this->assertStringNotContainsString('.50', $table);
    }

    private function deposit(CatalogueProduct $product, ?string $price, bool $withUsed = false): void
    {
        if ($price !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $price, 'is_available' => true, 'sort' => 0]);
        }
        if ($withUsed) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => '111', 'is_available' => true, 'sort' => 1]);
        }
    }

    /** @return array<string, string> product slug => text of its deposit cell */
    private function deposits(string $table): array
    {
        preg_match_all('~<tr><th scope="row"><a href="/product/([^"/]+)/"[^>]*>[^<]*</a></th>(?:<td>[^<]*</td>){7}<td>([^<]*)</td></tr>~', $table, $m);

        return array_combine($m[1], $m[2]);
    }

    public function test_the_deposit_is_the_last_column_and_a_missing_one_is_a_dash_never_zero(): void
    {
        $category = $this->category('dep');
        foreach (['a' => '3800.00', 'b' => '12500.40', 'c' => '0', 'd' => null] as $slug => $price) {
            $this->deposit($this->priced($category, "dep-{$slug}"), $price);
        }

        $table = $this->table($this->get($this->at('/category/dep/'))->getContent());

        $this->assertSame(['dep-a' => '3 800 грн', 'dep-b' => '12 500 грн', 'dep-c' => '—', 'dep-d' => '—'], $this->deposits($table));
        $this->assertSame(1, substr_count($table, 'Застава, грн</th>'), 'one header, nine columns');
        $this->assertSame(9, substr_count($table, '<th scope="col">'));
        $this->assertStringContainsString('colspan="9"', $table);
        $ru = $this->table($this->get($this->at('/ru/category/dep/'))->getContent());
        $this->assertStringContainsString('Залог, грн</th>', $ru);
    }

    public function test_the_number_is_the_one_the_product_card_prints_character_for_character(): void
    {
        $category = $this->category('same');
        foreach (['x' => ['4500.00', true], 'y' => ['999.50', false], 'z' => ['20000', true], 'w' => ['500', false]] as $slug => [$price, $used]) {
            $this->deposit($this->priced($category, "same-{$slug}"), $price, $used);
        }

        $list = $this->get($this->at('/category/same/'))->getContent();
        $table = $this->deposits($this->table($list));

        foreach ($table as $slug => $text) {
            $product = CatalogueProduct::where('slug', $slug)->first()->load('variants', 'tariff.tiers');
            $this->assertSame(number_format(CardPrices::of($product)['deposit'], 0, '', ' ').' грн', $text);
            $this->assertStringContainsString($text, preg_replace('~<section class="rental-price-table">.*?</section>~s', '', $list), 'the card prints it too');
        }
        // P-464: a product with a used variant (x, z) shows its price (111), the rest keep the new one.
        $this->assertSame(['same-x' => '111 грн', 'same-y' => '1 000 грн', 'same-z' => '111 грн', 'same-w' => '500 грн'], $table);
    }

    public function test_the_ninth_column_fits_a_narrow_screen_by_scrolling_the_box_not_the_page(): void
    {
        $css = file_get_contents(public_path('css/storefront.css'));

        $this->assertMatchesRegularExpression('~\.rental-price-table__scroll \{ overflow: auto;~', $css);
        preg_match('~\.rental-price-table__table \{[^}]*min-width: (\d+)px~', $css, $m);
        $this->assertGreaterThanOrEqual(800, (int) $m[1], 'nine columns of 88px at least');
    }

    public function test_the_excluded_category_is_no_block_even_when_it_has_products(): void
    {
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $category = $this->category('keep');
        $root = $this->category('prokat-turisticheskogo-snaryazheniya-Kiev');
        $root->update(['parent_id' => $category->id]);
        $this->priced($category, 'keep-a');
        $this->priced($root, 'root-a');

        $table = $this->table($this->get($this->at('/category/keep/'))->getContent());

        $this->assertStringContainsString('keep-a', $table);
        $this->assertStringNotContainsString('root-a', $table, 'shopProkat.plugin.php:1022-1024');
    }

    /**
     * P-456: legacy's `home.html` calls `showProkatPricesTable()` with no category. Every category
     * that is not excluded is a block, whatever its parent; the minimum is the same four.
     */
    public function test_the_home_page_holds_every_category_and_the_same_minimum_as_a_category(): void
    {
        $a = $this->category('home-a');
        $b = $this->category('home-b');
        $this->priced($a, 'ha-1');
        $this->priced($a, 'ha-2');
        $this->priced($b, 'hb-1');

        $this->assertSame('', $this->table($this->get($this->at('/'))->assertOk()->getContent()), '3 products: no table, as on a category');

        $this->priced($b, 'hb-2');
        $table = $this->table($this->get($this->at('/'))->assertOk()->getContent());

        $this->assertNotSame('', $table, '4 products: the table');
        foreach (['ha-1', 'ha-2', 'hb-1', 'hb-2'] as $slug) {
            $this->assertStringContainsString("/product/{$slug}/", $table);
        }
        $this->assertStringNotContainsString('rental-price-table__toggle"', $table, 'at the minimum: no fold, as on a category');

        $this->priced($b, 'hb-3');
        $this->assertStringContainsString('rental-price-table__toggle"', $this->table($this->get($this->at('/'))->getContent()));
    }

    public function test_the_home_page_skips_the_excluded_category_and_the_closed_and_follows_the_order_of_the_blocks(): void
    {
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $first = $this->category('home-first');
        $second = $this->category('home-second');
        $root = $this->category('prokat-turisticheskogo-snaryazheniya-Kiev');
        $off = $this->category('home-off', active: false);
        $first->update(['price_table_order' => 20]);
        $second->update(['price_table_order' => 10]);
        foreach ([$first, $second, $root, $off] as $category) {
            $this->priced($category, 'in-'.$category->slug);
        }

        $table = $this->table($this->get($this->at('/'))->getContent());
        preg_match_all('~<h3><a href="/category/([^"/]+)/"~', $table, $m);

        $this->assertSame(['home-second', 'home-first'], $m[1]);
    }

    public function test_the_russian_home_page_has_the_table_in_russian(): void
    {
        $category = $this->category('home-ru');
        $this->many($category, 4);

        $table = $this->table($this->get($this->at('/ru/'))->assertOk()->getContent());

        $this->assertStringContainsString('Цены аренды снаряжения в Киеве', $table);
        $this->assertStringContainsString('/ru/product/', $table);
    }

    public function test_the_category_page_still_holds_only_its_own_blocks_when_the_home_page_has_a_table(): void
    {
        config(['sites.prokat.price_table.minimum_products' => 1]);
        $mine = $this->category('mine');
        $other = $this->category('other');
        $this->priced($mine, 'mine-1');
        $this->priced($other, 'other-1');

        $this->assertStringContainsString('other-1', $this->table($this->get($this->at('/'))->getContent()));
        $category = $this->table($this->get($this->at('/category/mine/'))->getContent());
        $this->assertStringContainsString('mine-1', $category);
        $this->assertStringNotContainsString('other-1', $category);
    }
}
