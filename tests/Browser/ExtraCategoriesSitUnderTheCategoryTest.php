<?php

namespace Tests\Browser;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-679 (the owner, 17.12): «Додаткові категорії» stands DIRECTLY under «Категорія».
 *
 * Why a browser and not the schema: the schema already had the two fields next to each other - P-668 put
 * them one after the other in the code - and the screen still showed them on a diagonal, because the
 * section lays its children out two per row and the canonical one landed in the right-hand cell of one row
 * while the extra ones started the next. «Next to each other» is a fact about the code; «under» is a fact
 * about the rendering, and only a window answers it.
 *
 * So this measures the boxes: same left edge, one below the other, nothing drawn between them.
 */
class ExtraCategoriesSitUnderTheCategoryTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /**
     * Every field label of the form with the box it is drawn in.
     *
     * The label itself is measured, not the field's wrapper: Filament's wrapper class differs between a
     * plain input and a select with chips, and the first reading of this probe (`closest('[class*=fi-fo-
     * field-wrp]')`) fell through to the label's parent on one of the two and compared a 20 px box with a
     * 120 px one. A label is drawn at the top left of its field, which is all this question needs: which
     * column the field is in, and what is directly above and below it.
     */
    private const LABELS = <<<'JS'
        const labels = [...document.querySelectorAll('form label')]
            .map(l => ({text: l.textContent.trim(), ...(r => ({top: Math.round(r.top + window.scrollY), left: Math.round(r.left)}))(l.getBoundingClientRect())}))
            .filter(l => l.text !== '' && l.top > 0)
            .sort((a, b) => a.top - b.top);
        return [labels];
    JS;

    public function test_the_extra_categories_are_drawn_directly_under_the_canonical_category(): void
    {
        $category = $this->category('p679-cat', uk: 'Прокат наметів');
        $extra = $this->category('p679-extra', uk: '4-м намети');
        $product = $this->product('p679-prod', uk: 'Намет чотиримісний');
        // The membership comes first: the model refuses a canonical category that is not already among
        // `categories()` (ADR 0016), and the refusal is a RuntimeException, not a validation message.
        $product->categories()->attach([$category->id => ['sort' => 0], $extra->id => ['sort' => 1]]);
        $product->update(['catalogue_category_id' => $category->id]);

        $user = User::factory()->fullAccess()->create(['name' => 'Власниця Олена']);

        $this->browse(function (Browser $browser) use ($user, $product) {
            $this->viewport($browser, 1600, 1100);
            $browser->loginAs($user);
            $browser->visit(CatalogueProductResource::getUrl('edit', ['record' => $product->getKey()]));
            $browser->pause(900);

            [$labels] = $browser->script(self::LABELS)[0];
            $browser->screenshot('p679-product-form-1600');

            $canonical = collect($labels)->firstWhere('text', 'Категорія');
            $extra = collect($labels)->firstWhere('text', 'Додаткові категорії');
            fwrite(STDERR, "\nP-679 канонічна: ".json_encode($canonical, JSON_UNESCAPED_UNICODE).', додаткові: '.json_encode($extra, JSON_UNESCAPED_UNICODE)."\n");

            $this->assertNotNull($canonical, 'the canonical «Категорія» is on the screen');
            $this->assertNotNull($extra, 'and so is «Додаткові категорії»');

            // The same column: equal left edges. This is the assertion the old layout failed - the extra
            // ones were drawn in the other column, roughly 600 px to the left of the canonical one.
            $this->assertSame($canonical['left'], $extra['left'], 'both fields start at the same edge');
            $this->assertGreaterThan($canonical['top'], $extra['top'], 'the extra ones are below, not beside');

            // And DIRECTLY below: no other field OF THIS COLUMN is drawn between the two. The column is
            // part of the question - the other column of the section goes on with its own fields beside
            // them, and «Прокатна довідка» standing there at 777 px is the form being full, not a field
            // wedged between these two.
            $between = collect($labels)
                ->filter(fn (array $l): bool => $l['left'] === $canonical['left']
                    && $l['top'] > $canonical['top'] && $l['top'] < $extra['top'])
                ->pluck('text')
                ->all();
            $this->assertSame([], $between, 'nothing of this column stands between them: '.implode(', ', $between));
        });
    }
}
