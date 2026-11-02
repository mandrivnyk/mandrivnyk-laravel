<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-592: «Порівняння» in a real Chrome.
 *
 * Two things can only be answered here. «Лише різні» is MARKUP - a checkbox and a CSS rule, as the price table's
 * fold is - and whether a browser really hides those rows is a question for a browser. And taking a column off is
 * a click that has to change the cookie, the table and the counter at once.
 */
class ComparisonTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private ?CatalogueProductType $type = null;

    private array $attributes = [];

    private int $seq = 0;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function arrive(Browser $browser, string $path): void
    {
        $browser->visit($this->origin().$path);
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit($this->origin().$path);
    }

    /** @param array<string, string> $features */
    private function thing(string $slug, string $uk, array $features, int $step = 100): CatalogueProduct
    {
        $this->type ??= tap(CatalogueProductType::create(['code' => 'p592b-type', 'sort' => 1]), function (CatalogueProductType $type) {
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
                    'code' => 'p592b-'.++$this->seq, 'value_type' => AttributeValueType::Varchar,
                    'is_selectable' => false, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => $this->seq,
                ]);
                $attribute->translations()->create(['locale' => 'uk', 'name' => $name]);
                $attribute->translations()->create(['locale' => 'ru', 'name' => $name]);
                $this->type->attributes()->attach($attribute->id, ['sort' => $this->seq]);
                $this->attributes[$name] = $attribute;
            }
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

    private const READ = <<<'JS'
        const rows = [].map.call(document.querySelectorAll('.compare-table tbody tr'), tr => ({
            name: tr.querySelector('th').textContent.trim(),
            same: tr.classList.contains('is-same'),
            seen: tr.checkVisibility(),
        }));
        return [{
            rows,
            columns: document.querySelectorAll('[data-compare-column]').length,
            count: document.querySelector('[data-bar-node="compare"] [data-bar-count]').textContent,
        }];
    JS;

    public function test_two_marked_things_stand_side_by_side_and_only_different_hides_the_rest(): void
    {
        $tent = $this->thing('p592b-tent', 'Намет', ['Місць' => '3', 'Матеріал' => 'нейлон'], step: 100);
        $bag = $this->thing('p592b-bag', 'Рюкзак', ['Місць' => '1', 'Матеріал' => 'нейлон'], step: 50);

        $this->browse(function (Browser $browser) use ($bag) {
            $this->viewport($browser, 1280, 950);
            $this->arrive($browser, '/product/p592b-tent/');
            $browser->script('document.querySelector(\'[data-list-toggle="compare"]\').click();');
            $browser->pause(250);
            $browser->visit($this->origin().'/product/p592b-bag/')->pause(250);
            $browser->script('document.querySelector(\'[data-list-toggle="compare"]\').click();');
            $browser->pause(250);

            $browser->visit($this->origin().'/compare/')->pause(300);
            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertSame(2, $seen['columns']);
            $this->assertSame('2', $seen['count']);
            // P-596: the rates are rows of the same table and stand first - the tent costs twice the bag at every
            // tier, so all three differ; «Матеріал» is нейлон for both and is the row «лише різні» exists for.
            $this->assertSame(
                [['за 2* дні', false, true], ['за 5 днів', false, true], ['за 10 днів', false, true], ['Місць', false, true], ['Матеріал', true, true]],
                array_map(fn (array $row) => [$row['name'], $row['same'], $row['seen']], $seen['rows']),
            );
            $browser->screenshot('p592-compare-all');

            // «Лише різні» is a checkbox and a rule - no script ran to hide anything.
            $browser->click('label[for="compare-diff"]')->pause(250);
            $after = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame(
                [true, true, true, true, false],
                array_map(fn (array $row) => $row['seen'], $after['rows']),
                'the row that is the same everywhere is gone - and a rate row obeys the switch exactly as a characteristic does',
            );
            $browser->screenshot('p592-compare-diff');

            // And a column comes off: the cookie, the table and the counter together.
            $browser->click('label[for="compare-diff"]')->pause(200);
            $browser->script('document.querySelector(\'[data-list-remove="compare"][data-product="'.$bag->id.'"]\').click();');
            $browser->pause(1200);
            $browser->assertSee('Щоб порівняти, позначте принаймні два товари.');
            $this->assertSame('1', $browser->driver->executeScript('return document.querySelector(\'[data-bar-node="compare"] [data-bar-count]\').textContent;'));
        });
    }
}
