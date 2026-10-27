<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\DepositText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-492 (owner's words, 26.10): "the deposit must be built and printed by ONE code, and it must be the same
 * in every place". Before this it was written eight ways with five language keys; what is held here is that
 * there is exactly one printer and one format, and that the surfaces agree on them.
 *
 * The one printer is the component `components/storefront/deposit.blade.php` fed by {@see DepositText}. The
 * three-line shape of a list (P-477) survives as a CSS modifier, which is a LOOK and not a second wording -
 * `TheDepositIsThreeLinesOnEveryListTest` compares the words of a list with the product page's directly.
 */
class OneCodePrintsTheDepositTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** The storefront views and the storefront script - everything that could print a deposit of its own. */
    private function storefrontSources(): array
    {
        $files = [];
        foreach ((new Finder)->files()->in(resource_path('views/sites/prokat'))->name('*.blade.php') as $file) {
            $files[$file->getRelativePathname()] = $file->getContents();
        }
        $files['public/js/calculator.js'] = (string) file_get_contents(public_path('js/calculator.js'));

        return $files;
    }

    public function test_nothing_but_the_component_formats_a_deposit(): void
    {
        $offenders = [];
        foreach ($this->storefrontSources() as $name => $source) {
            foreach (preg_split('/\R/', $source) as $i => $line) {
                $deposit = stripos($line, 'deposit') !== false || str_contains($line, 'застав') || str_contains($line, 'Застав');
                if (! $deposit) {
                    continue;
                }
                // A deposit line that formats money itself, or glues the "or" word, is a second printer. A line
                // that CALLS the one formatter is the opposite of an offender, and a comment is not code.
                $trimmed = ltrim($line);
                if (str_contains($line, 'DepositText::') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '{{--')) {
                    continue;
                }
                if (preg_match('/number_format|money\(/', $line) === 1 || str_contains($line, "sites.calculator.or")) {
                    $offenders[] = $name.':'.($i + 1).' '.trim($line);
                }
            }
        }

        $this->assertSame([], $offenders, 'a deposit is formatted outside the one component');
    }

    public function test_the_five_keys_for_one_word_are_one_key(): void
    {
        app()->setLocale('uk');
        $uk = (string) file_get_contents(lang_path('uk/sites.php'));

        $this->assertSame('Застава', __('sites.deposit.label'), 'the one word');
        $this->assertSame('АБО', __('sites.deposit.or'));
        // The table header keeps a key of its own, and that is a statement, not a copy: it carries the unit
        // for a column of bare numbers.
        $this->assertSame('Застава, грн', __('sites.price_table.deposit'));
        $this->assertSame(1, substr_count($uk, "'deposit' => ['label'"), 'one place says the word');
        foreach (['sites.cart.deposit', 'sites.card.deposit', 'sites.calculator.deposit'] as $gone) {
            $this->assertSame($gone, __($gone), "{$gone} is not a key any more: the one word replaced it");
        }
    }

    public function test_every_surface_prints_the_deposit_in_the_one_format(): void
    {
        $product = $this->product('p492');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 20, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 4000, 'is_available' => true, 'sort' => 0]);
        $this->category('cat')->products()->attach($product->id, ['sort' => 0]);

        // DepositText reads the currency word from the page's language, so a direct call needs a locale -
        // inside a request the middleware has already set it.
        app()->setLocale('uk');
        $sum = DepositText::money(4000);
        $this->assertSame('4 000 грн', $sum, 'the one money format of a deposit');

        // the product page and the list: the whole text
        $this->assertStringContainsString($sum, $this->get($this->at('/product/p492/'))->assertOk()->getContent());
        $this->assertStringContainsString($sum, $this->get($this->at('/category/cat/'))->assertOk()->getContent());

        // the cart and the checkout: the same format of the sum (their strip with the variants is P-493)
        $this->post($this->at('/cart/add/'), ['product' => 'p492', 'from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1]);
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        // P-493: no deposit column and no deposit row of the totals - one strip under the table, for the
        // whole cart, printed by the same component.
        $this->assertStringContainsString('<span class="deposit__sum">'.$sum.'</span>', $cart);
        $this->assertStringNotContainsString('cart__deposit', $cart, 'neither the cell nor the totals row is there');
        $this->assertStringContainsString(__('sites.cart.deposit_total'), $cart, 'the strip says whose sum it is');

        // the calculator is given the same words, not the pieces to glue
        $answer = $this->postJson($this->at('/product/p492/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1])->assertOk()->json();
        $this->assertSame($sum, $answer['deposit_text']['sum']);
        $this->assertSame(['АБО вод. посв. + 2 000 грн', 'АБО закорд. паспорт (біом.) + 2 000 грн'], array_column($answer['deposit_text']['parts'], 'text'));
        // The pieces travel beside the finished words, because the document name is what must never break (P-492).
        $this->assertSame(['вод. посв.', 'закорд. паспорт (біом.)'], array_column($answer['deposit_text']['parts'], 'name'));
    }

    public function test_no_deposit_means_no_words_at_all_so_the_calculator_prints_nothing(): void
    {
        $product = $this->product('p492-sold');
        $product->update(['is_rentable' => false]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 361, 'is_available' => true, 'sort' => 0]);

        // P-478: a thing that is sold asks no deposit, so DepositText hands back nothing - never "0 грн",
        // never "+ 0 грн". The script prints `data.deposit_text ? … : ''`, so an absent key empties the node.
        app()->setLocale('uk');
        $this->assertNull(DepositText::forSum(null));
        $this->assertNull(DepositText::forSum(0));
        $this->assertStringNotContainsString('class="deposit', $this->get($this->at('/product/p492-sold/'))->assertOk()->getContent());
        $this->assertStringContainsString("data.deposit_text ? data.deposit_text.sum : ''", (string) file_get_contents(public_path('js/calculator.js')));
    }
}
