<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\ProductComparison;
use App\Modules\Sites\Catalogue\ProductPage;
use App\Modules\Sites\Support\GuestLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-592: «Порівняння» - the marked things side by side.
 *
 * The one claim worth a guard above all the others: the characteristics in the table are the ones the PRODUCT PAGE
 * prints, not a second reading of the catalogue. It is asked here by taking the page's own rows and finding them in
 * the table - so the day the two part company, this says so.
 *
 * `same` is legacy's rule and is the thing «лише різні» hides, so it is asked in all three shapes: equal
 * everywhere, different somewhere, and missing from one product (which is a difference, not a match).
 */
class ComparisonTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private ?CatalogueProductType $type = null;

    /** @var array<string, CatalogueAttribute> */
    private array $attributes = [];

    private int $seq = 0;

    /**
     * A thing of ONE product type with the named characteristics - the shape the product page draws its rows from.
     *
     * @param  array<string, string>  $features  name => value
     */
    private function thing(string $slug, string $uk, array $features = [], int $step = 100): CatalogueProduct
    {
        $this->type ??= tap(CatalogueProductType::create(['code' => 'p592-type', 'sort' => 1]), function (CatalogueProductType $type) {
            $type->translations()->create(['locale' => 'uk', 'name' => 'Спорядження']);
            $type->translations()->create(['locale' => 'ru', 'name' => 'Снаряжение']);
        });

        $product = $this->product($slug, uk: $uk);
        $product->update(['catalogue_product_type_id' => $this->type->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 10]);
        for ($day = 1; $day <= 10; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => $step * $day]);
        }

        foreach ($features as $name => $value) {
            if (! isset($this->attributes[$name])) {
                $attribute = CatalogueAttribute::create([
                    'code' => 'p592-attr-'.++$this->seq, 'value_type' => AttributeValueType::Varchar,
                    'is_selectable' => false, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => $this->seq,
                ]);
                $attribute->translations()->create(['locale' => 'uk', 'name' => $name]);
                $attribute->translations()->create(['locale' => 'ru', 'name' => $name]);
                $this->type->attributes()->attach($attribute->id, ['sort' => $this->seq]);
                $this->attributes[$name] = $attribute;
            }
            /*
             * A value is always a row of the attribute's own dictionary (the schema has no free text), and the
             * dictionary is SHARED: `UNIQUE (feature_id, value)` - the very index CLAUDE.md names as the thing
             * that keeps the domains of two attributes apart. Two things with the same value point at one row.
             */
            $option = CatalogueAttributeValueOption::firstOrCreate(
                ['catalogue_attribute_id' => $this->attributes[$name]->id, 'value' => $value],
                ['sort' => ++$this->seq],
            );
            if ($option->wasRecentlyCreated) {
                $option->translations()->create(['locale' => 'uk', 'value' => $value]);
                $option->translations()->create(['locale' => 'ru', 'value' => $value]);
            }
            CatalogueAttributeValue::create([
                'catalogue_product_id' => $product->id,
                'catalogue_attribute_id' => $this->attributes[$name]->id,
                'catalogue_attribute_value_option_id' => $option->id,
                'sort' => $this->seq,
            ]);
        }

        return $product->fresh();
    }

    private function page(string $cookie): string
    {
        return $this->withUnencryptedCookie(GuestLists::COMPARE, $cookie)
            ->get($this->at('/compare/'))->assertOk()->getContent();
    }

    /** @return array<string, array{0: string, 1: bool}> row name => [cells joined, is it marked the same] */
    private function tableOf(string $html): array
    {
        // `@class([...])` prints nothing when every condition is false, which leaves `<tr >` - so the row is read
        // with whatever its tag carries, and «is it the same» is asked of that tag.
        preg_match_all('~<tr([^>]*)>\s*<th scope="row">([^<]+)</th>(.*?)</tr>~s', $html, $rows, PREG_SET_ORDER);
        $read = [];
        foreach ($rows as $row) {
            preg_match_all('~<td>([^<]*)</td>~', $row[3], $cells);
            $read[trim($row[2])] = [implode('|', array_map('trim', $cells[1])), str_contains($row[1], 'is-same')];
        }

        return $read;
    }

    public function test_the_table_stands_two_things_side_by_side_with_the_pages_own_characteristics(): void
    {
        $tent = $this->thing('p592-tent', 'Намет', ['Місць' => '3', 'Матеріал' => 'нейлон']);
        $bag = $this->thing('p592-bag', 'Рюкзак', ['Місць' => '1', 'Матеріал' => 'нейлон']);

        $html = $this->page($bag->id.','.$tent->id);

        $this->assertStringContainsString('<h1>Порівняння</h1>', $html);
        // The columns are the two things, newest first, and each is a link to its page.
        $this->assertStringContainsString('data-compare-column="'.$bag->id.'"', $html);
        $this->assertStringContainsString('href="/product/p592-tent/"', $html);

        $table = $this->tableOf($html);
        $this->assertSame('1|3', $table['Місць'][0], 'the cells stand in the order of the columns');
        $this->assertFalse($table['Місць'][1], 'different values are not the same');
        $this->assertSame('нейлон|нейлон', $table['Матеріал'][0]);
        $this->assertTrue($table['Матеріал'][1], 'equal everywhere is the same, which «лише різні» hides');

        // And they are the PRODUCT PAGE's own rows - asked of the page, not copied here.
        foreach ((new ProductPage($tent, 'uk'))->attributes()['rows'] as $row) {
            $this->assertArrayHasKey($row['name'], $table, 'the page prints a characteristic the table does not');
        }
    }

    /** Legacy's rule: a product that simply lacks a characteristic makes the row a difference, not a match. */
    public function test_a_characteristic_one_thing_has_not_got_is_a_difference(): void
    {
        $tent = $this->thing('p592-a', 'Намет', ['Місць' => '3', 'Колір' => 'зелений']);
        $bag = $this->thing('p592-b', 'Рюкзак', ['Місць' => '3']);

        $table = $this->tableOf($this->page($tent->id.','.$bag->id));

        $this->assertSame('3|3', $table['Місць'][0]);
        $this->assertTrue($table['Місць'][1]);
        $this->assertSame('зелений|—', $table['Колір'][0], 'a dash where there is nothing');
        $this->assertFalse($table['Колір'][1], '«it has none» is a difference, and hiding it would hide the answer');
    }

    public function test_fewer_than_two_is_nothing_to_compare(): void
    {
        $tent = $this->thing('p592-one', 'Намет', ['Місць' => '3']);

        $this->assertStringContainsString('Щоб порівняти, позначте принаймні два товари.', $this->page((string) $tent->id));
        $this->assertStringContainsString('Щоб порівняти, позначте принаймні два товари.', $this->get($this->at('/compare/'))->assertOk()->getContent());
        $this->assertSame(ProductComparison::LEAST, 2);
    }

    /** Ours, and legacy has none: its action prints a column for every id the cookie holds. */
    public function test_a_longer_list_shows_the_newest_few_and_says_that_it_did(): void
    {
        $ids = [];
        for ($n = 0; $n < ProductComparison::COLUMNS + 2; $n++) {
            $ids[] = $this->thing('p592-many-'.$n, 'Річ '.$n, ['Місць' => (string) $n])->id;
        }

        $html = $this->page(implode(',', array_reverse($ids)));

        $this->assertSame(ProductComparison::COLUMNS, preg_match_all('~data-compare-column="~', $html));
        $this->assertStringContainsString('Позначено '.count($ids).'; поруч стоять найновіші '.ProductComparison::COLUMNS.'.', $html);
        // The newest are the ones standing: the cookie's head, not its tail.
        $this->assertStringContainsString('data-compare-column="'.end($ids).'"', $html);
        $this->assertStringNotContainsString('data-compare-column="'.$ids[0].'"', $html);
    }

    /** The switch is markup, so it works with no script at all (the same choice as the price table's fold, P-325). */
    public function test_only_different_is_a_checkbox_and_a_rule_not_a_script(): void
    {
        $tent = $this->thing('p592-c', 'Намет', ['Місць' => '3']);
        $bag = $this->thing('p592-d', 'Рюкзак', ['Місць' => '3']);

        $html = $this->page($tent->id.','.$bag->id);

        $this->assertMatchesRegularExpression('~<input type="checkbox" id="compare-diff" class="compare-fold">\s*<label for="compare-diff">Лише різні</label>~u', $html);
        $this->assertStringContainsString(
            '.compare-switch:has(.compare-fold:checked) ~ .compare-scroll .compare-table tr.is-same { display: none; }',
            (string) file_get_contents(base_path('public/css/storefront.css')),
        );
    }

    /**
     * P-596 (owner, 02.11): the rates are ROWS, first, in the same shape as the characteristics - so one day of two
     * things is read across one line instead of up and down two column heads.
     */
    public function test_the_rates_stand_as_rows_before_the_characteristics(): void
    {
        $tent = $this->thing('p596-tent', 'Намет', ['Місць' => '3'], step: 100);
        $bag = $this->thing('p596-bag', 'Рюкзак', ['Місць' => '1'], step: 40);

        $html = $this->page($tent->id.','.$bag->id);
        $table = $this->tableOf($html);

        $this->assertSame('200 грн|80 грн', $table['за 2* дні'][0], 'the weekend pair, with legacy\'s own star');
        $this->assertSame('500 грн|200 грн', $table['за 5 днів'][0]);
        $this->assertSame('1 000 грн|400 грн', $table['за 10 днів'][0]);
        $this->assertFalse($table['за 2* дні'][1], 'different rates are a difference');

        // First in the table, before whatever the things are made of.
        $names = array_keys($table);
        $this->assertSame(['за 2* дні', 'за 5 днів', 'за 10 днів', 'Місць'], $names);

        // And the head of a column no longer repeats them: one number, one place.
        $this->assertStringNotContainsString('compare-rates', $html);
        $this->assertSame(6, substr_count($html, 'грн</td>'), 'three rows of money, a cell of it per thing - and nowhere else');
    }

    /** The numbers are the card's own - a row here can never show a sum the tile of the same thing does not. */
    public function test_a_rate_row_says_what_the_tile_of_the_same_thing_says(): void
    {
        $tent = $this->thing('p596-one', 'Намет', ['Місць' => '3'], step: 70);
        $bag = $this->thing('p596-two', 'Рюкзак', ['Місць' => '1'], step: 40);
        $category = $this->category('p596-cat');
        foreach ([$tent, $bag] as $product) {
            $category->products()->attach($product->id, ['sort' => 0]);
            CatalogueProduct::whereKey($product->id)->update(['catalogue_category_id' => $category->id]);
        }

        $table = $this->tableOf($this->page($tent->id.','.$bag->id));
        $listing = $this->get($this->at('/category/p596-cat/'))->assertOk()->getContent();

        foreach (explode('|', $table['за 5 днів'][0]) as $money) {
            $this->assertStringContainsString($money, $listing, 'the listing prints the very same sum');
        }
    }

    public function test_a_rate_every_thing_agrees_on_is_marked_the_same_and_a_day_nobody_has_is_no_row(): void
    {
        $tent = $this->thing('p596-a', 'Намет', ['Місць' => '3'], step: 50);
        $bag = $this->thing('p596-b', 'Рюкзак', ['Місць' => '1'], step: 50);

        $table = $this->tableOf($this->page($tent->id.','.$bag->id));

        $this->assertSame('250 грн|250 грн', $table['за 5 днів'][0]);
        $this->assertTrue($table['за 5 днів'][1], '«лише різні» hides a day they agree on, as it hides a characteristic');

        // A thing with no tariff at all has no rate to show, and a day nobody has is not a line of dashes.
        $bare = $this->product('p596-bare', uk: 'Без тарифу');
        $withTariff = $this->thing('p596-c', 'З тарифом', ['Місць' => '2'], step: 30);
        $two = $this->tableOf($this->page($bare->id.','.$withTariff->id));
        $this->assertSame('—|60 грн', $two['за 2* дні'][0], 'a dash where the thing has no rate');
        $this->assertFalse($two['за 2* дні'][1]);
    }

    public function test_an_unpublished_thing_does_not_stand_in_the_table(): void
    {
        $tent = $this->thing('p592-e', 'Намет', ['Місць' => '3']);
        $gone = $this->thing('p592-f', 'Зниклий', ['Місць' => '1']);
        $gone->update(['is_published' => false]);
        $third = $this->thing('p592-g', 'Третій', ['Місць' => '2']);

        $html = $this->page($gone->id.','.$tent->id.','.$third->id);

        $this->assertStringNotContainsString('Зниклий', $html);
        $this->assertSame(2, preg_match_all('~data-compare-column="~', $html));
    }
}
