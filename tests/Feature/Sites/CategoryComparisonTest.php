<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-480: the table that compares the subcategories of tents (40) and sleeping bags (42) by numbers. Every page is a real
 * HTTP request. This test builds a park in miniature and checks the RULE. The nine real rows were compared by CategoryComparison::rows()
 * on the dev data, 2026-10-26, and equal what the live site prints (models | weight | day | weekend, "from" omitted):
 *   1-м 1 | 1,25 | 400 | 500;  2-м 9 | 2,01–4 | 150–800 | 250;  3-м 8 | 2,5–5,6 | 170–1000 | 280;  4-м 5 | 4,9–9,4 | 300–1100 | 600;
 *   кемпінгові 3 | 7,6–9,4 | 1100 | 1100;  тенти 5 | 0,7–13,4 | 400–1100 | 400;  зимові 6 | 3,1–5,3 | 400–1100 | 450;
 *   спальники: літній 8 | −7…+10 °C | 0,9–2,01 | 150–200 | 190;  зимовий 6 | −18…−3 °C | 1,49–2,26 | 200–350 | 300.
 * They are in the park of one machine, so no test can hold them; the miniature holds the same cases of the rule.
 */
class CategoryComparisonTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function section(string $slug, int $legacyId): CatalogueCategory
    {
        $category = $this->category($slug);
        $category->update(['legacy_id' => $legacyId]);

        return $category;
    }

    private function sub(CatalogueCategory $parent, string $slug, int $legacyId, ?string $uk = null): CatalogueCategory
    {
        $sub = $this->category($slug, uk: $uk);
        $sub->update(['legacy_id' => $legacyId, 'parent_id' => $parent->id]);

        return $sub;
    }

    /** @param  array<int, int|float>  $tiers  day => price; null = a tariff row with no tiers at all */
    private function item(CatalogueCategory $in, string $slug, ?array $tiers, array $facts = [], bool $published = true, bool $rentable = true): CatalogueProduct
    {
        $product = $this->product($slug, $published);
        $product->update(['is_rentable' => $rentable]);
        $in->products()->attach($product->id, ['sort' => 0]);
        if ($tiers !== null) {
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 25, 'tier_count' => 14]);
            foreach ($tiers as $day => $price) {
                $tariff->tiers()->create(['day' => $day, 'price' => $price]);
            }
        }
        foreach ($facts as $code => $text) {
            $unit = in_array($code, ['ves', 'weight'], true) ? 'kg' : null;
            $attribute = CatalogueAttribute::firstOrCreate(['code' => $code], ['value_type' => $unit === null ? 'varchar' : 'dimension.weight', 'unit' => $unit, 'status' => 'public', 'sort' => 0]);
            $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => (string) $text], ['value_numeric' => $unit === null ? null : (float) $text]);
            CatalogueAttributeValue::create(['catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id, 'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0]);
        }

        return $product;
    }

    /** @return list<list<string>> the cells of every body row of the first table, as text */
    private function table(string $html): array
    {
        $this->assertSame(1, preg_match('~<table class="seo-hub__table">(.*?)</table>~s', $html, $table), 'the comparison table is on the page');
        preg_match_all('~<tr>(.*?)</tr>~s', explode('<tbody>', $table[1])[1], $rows);

        return array_map(function (string $row) {
            preg_match_all('~<t[hd][^>]*>(.*?)</t[hd]>~s', $row, $cells);

            return array_map(fn (string $c) => trim(html_entity_decode(strip_tags($c))), $cells[1]);
        }, $rows[1]);
    }

    private function headCells(string $html): array
    {
        preg_match('~<thead>(.*?)</thead>~s', $html, $head);
        preg_match_all('~<th[^>]*>(.*?)</th>~s', $head[1], $cells);

        return array_map(fn (string $c) => html_entity_decode(strip_tags($c)), $cells[1]);
    }

    public function test_a_row_is_the_models_that_pass_all_three_legacy_conditions_and_its_figures_follow_the_rule(): void
    {
        $tents = $this->section('tents', 40);
        $two = $this->sub($tents, 'two-person', 115, '2-м намети');
        // Passes: published, rentable, a tier of day 1 above zero. Production's "2-м намети": 9 models, 2,01-4 kg, 150-800, from 250.
        $this->item($two, 'two-light', [1 => 150, 2 => 250], ['ves' => '2.01']);
        $this->item($two, 'two-heavy', [1 => 800, 2 => 400], ['ves' => '4']);
        // Each of these is OUT of the table (legacy: p.status > 0, sp.enabled > 0, sp.price_1 > 0).
        $this->item($two, 'two-draft', [1 => 50, 2 => 50], ['ves' => '0.1'], published: false);
        $this->item($two, 'two-not-for-rent', [1 => 50, 2 => 50], ['ves' => '0.1'], rentable: false);
        $this->item($two, 'two-no-tier', [], ['ves' => '9']);
        $this->item($two, 'two-zero-price', [1 => 0, 2 => 70], ['ves' => '9']);

        $html = $this->get($this->at('/category/tents/'))->assertOk()->getContent();

        $this->assertSame(['Розділ', 'Моделей', 'Вага', 'Доба, грн', 'Вихідні (Пт–Пн), грн'], $this->headCells($html));
        $this->assertSame([['2-м намети', '2', '2,01–4 кг', '150–800', 'від 250']], $this->table($html));
        $this->assertSame(1, preg_match('~<th scope="row"><a href="[^"]*/category/two-person/">2-м намети</a></th>~', $html), 'the name is a link to the subcategory');
        $this->assertStringContainsString('Порівняння наметів (палаток) у прокаті', $html);
    }

    public function test_a_subcategory_where_no_product_has_a_day_one_price_gets_no_row_and_the_unpriced_one_is_still_listed(): void
    {
        $tents = $this->section('tents', 40);
        $four = $this->sub($tents, 'four-person', 117, '4-м намети');
        $this->item($four, 'four-priced', [1 => 300, 2 => 600], ['ves' => '4.9']);
        // Production's "prokat-palatki-minima-4": a tariff row, no tier of day 1 - listed on the page, absent from the table (5 of 6).
        $this->item($four, 'four-minima', [], []);
        $empty = $this->sub($tents, 'empty-sub', 119, 'Порожній розділ');
        $this->item($empty, 'empty-unpriced', [2 => 100]);

        $html = $this->get($this->at('/category/tents/'))->assertOk()->getContent();
        $rows = $this->table($html);

        $this->assertSame([['4-м намети', '1', '4,9 кг', '300', 'від 600']], $rows, 'the empty subcategory has no row at all');
        $this->assertStringNotContainsString('Порожній розділ</a></th>', $html);

        $page = $this->get($this->at('/category/four-person/'))->assertOk()->getContent();
        $this->assertStringContainsString('Товар four-minima', $page, 'the page of the subcategory still lists the unpriced model: 2 there, 1 in the table');
    }

    public function test_empty_cells_are_a_dash_and_a_text_weight_is_not_a_number(): void
    {
        $tents = $this->section('tents', 40);
        $one = $this->sub($tents, 'one-person', 118, '1-м намети');
        // Weight only as text (`ves1`): counted, but no number to range over. No tier of day 2: no weekend.
        $this->item($one, 'one-text', [1 => 400], ['ves1' => 'M: 140 г, L: 170 г']);

        $this->assertSame([['1-м намети', '1', '—', '400', '—']], $this->table($this->get($this->at('/category/tents/'))->getContent()));
    }

    public function test_the_rows_stand_in_the_order_production_prints_them_not_ours(): void
    {
        $tents = $this->section('tents', 40);
        // Created in the opposite order, all with sort 0: the listing's own order is the creation order.
        foreach ([105 => 'winter', 119 => 'tents-sub', 117 => 'four', 116 => 'three', 115 => 'two', 118 => 'one'] as $legacyId => $slug) {
            $sub = $this->sub($tents, $slug, $legacyId, "Розділ {$legacyId}");
            $this->item($sub, "item-{$slug}", [1 => 100, 2 => 90]);
        }
        $extra = $this->sub($tents, 'unnamed', 999, 'Розділ 999');
        $this->item($extra, 'item-unnamed', [1 => 100]);

        $names = array_column($this->table($this->get($this->at('/category/tents/'))->getContent()), 0);

        $this->assertSame(['Розділ 118', 'Розділ 115', 'Розділ 116', 'Розділ 117', 'Розділ 119', 'Розділ 105', 'Розділ 999'], $names);
    }

    public function test_the_sleeping_bags_table_has_the_comfort_column_and_reads_the_temperature_as_legacy_does(): void
    {
        $bags = $this->section('bags', 42);
        $summer = $this->sub($bags, 'summer', 104, 'Літній');
        foreach (['-7', '+10', '0', 'o'] as $i => $temperature) {
            $this->item($summer, "summer-{$i}", [1 => 150 + $i, 2 => 200 + $i], ['ves' => '0.9', 'temperatura_c_comfort' => $temperature]);
        }
        $winter = $this->sub($bags, 'winter', 103, 'Зимовий');
        $this->item($winter, 'winter-a', [1 => 200, 2 => 300], ['ves' => '1.49', 'temperatura_c_comfort' => '−18']);
        $this->item($winter, 'winter-b', [1 => 350, 2 => 400], ['ves' => '2.26', 'temperatura_c_comfort' => '-3']);
        $single = $this->sub($bags, 'single', 1042, 'Один');
        $this->item($single, 'single-a', [1 => 100], ['temperatura_c_comfort' => '+5']);

        $html = $this->get($this->at('/category/bags/'))->assertOk()->getContent();

        $this->assertSame(['Розділ', 'Моделей', 'Комфорт', 'Вага', 'Доба, грн', 'Вихідні (Пт–Пн), грн'], $this->headCells($html));
        $this->assertSame([
            ['Літній', '4', '−7…+10 °C', '0,9 кг', '150–153', 'від 200'],
            ['Зимовий', '2', '−18…−3 °C', '1,49–2,26 кг', '200–350', 'від 300'],
            ['Один', '1', '+5 °C', '—', '100', '—'],
        ], $this->table($html), 'the typographic minus, one ellipsis sign, a "text without a number" ("o") ignored, not read as zero');
        $this->assertStringContainsString('Порівняння спальників за температурою', $html);
    }

    public function test_the_table_stands_under_the_list_above_the_price_table_and_only_in_ukrainian_on_the_first_page(): void
    {
        // P-561: the owner moved it down (29.10); the intro stays on top, the advice and the questions at the bottom.
        foreach ([[42, 'bags'], [40, 'tents']] as [$legacyId, $slug]) {
            $section = $this->section($slug, $legacyId);
            $summer = $this->sub($section, "{$slug}-summer", 1000 + $legacyId, 'Літній');
            for ($i = 1; $i <= 31; $i++) {
                $this->item($section, "{$slug}-{$i}", [1 => 100, 2 => 90]);
            }
            $this->item($summer, "{$slug}-summer-a", [1 => 150, 2 => 200]);
            // The price table reads a product's own category column, not the pivot.
            CatalogueProduct::query()->where('slug', 'like', "{$slug}-%")->update(['catalogue_category_id' => $section->id]);

            $first = $this->get($this->at("/category/{$slug}/"))->assertOk()->getContent();
            $at = [
                'intro' => strpos($first, 'seo-landing seo-landing--intro'),
                // P-620: the subcategories are CHIPS in the owner's design; the ORDER they stand in is what
                // this test is about, and it is unchanged.
                'buttons' => strpos($first, 'class="ct-chips"'),
                'list' => strpos($first, 'id="product-list"'),
                'table' => strpos($first, 'class="seo-landing" aria-labelledby="seo-compare-title"'),
                'prices' => strpos($first, 'class="rental-price-table"'),
                'support' => strpos($first, 'seo-landing seo-landing--support'),
                'faq' => strpos($first, 'seo-hub-faq'),
            ];
            foreach ($at as $name => $position) {
                $this->assertNotFalse($position, "{$slug}: {$name} is on the page");
            }
            $this->assertTrue($at['intro'] < $at['buttons'] && $at['buttons'] < $at['list'] && $at['list'] < $at['table'], "{$slug}: intro, buttons, list, then the table");
            $this->assertTrue($at['table'] < $at['prices'] && $at['prices'] < $at['support'] && $at['support'] < $at['faq'], "{$slug}: the table, then the price table, then the advice and the questions");
            $this->assertSame(1, substr_count($first, 'id="seo-compare-title"'), "{$slug}: one comparison block");
            $this->assertStringContainsString('seo-hub__scroll', $first);

            $this->assertStringNotContainsString('seo-hub__table', $this->get($this->at("/ru/category/{$slug}/"))->getContent(), 'production prints it in Ukrainian only');
            $second = $this->get($this->at("/category/{$slug}/?page=2"))->assertOk()->getContent();
            $this->assertStringNotContainsString('seo-hub__table', $second, 'the first page only');
            $this->assertStringNotContainsString('seo-compare-title', $second, 'the first page only');
        }
    }

    public function test_a_section_other_than_the_two_named_has_no_table(): void
    {
        $other = $this->section('shoes', 41);
        $sub = $this->sub($other, 'shoes-sub', 500, 'Підрозділ');
        $this->item($sub, 'shoes-a', [1 => 100]);
        $own = $this->category('own-section');
        $this->item($this->sub($own, 'own-sub', 501), 'own-a', [1 => 100]);

        $this->assertStringNotContainsString('seo-hub__table', $this->get($this->at('/category/shoes/'))->getContent());
        $this->assertStringNotContainsString('seo-hub__table', $this->get($this->at('/category/own-section/'))->getContent());
    }
}
