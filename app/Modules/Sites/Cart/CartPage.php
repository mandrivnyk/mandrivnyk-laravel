<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\ShopTime;
use App\Modules\Sites\Catalogue\CardPrices;
use App\Modules\Sites\Catalogue\ProductPage;
use App\Modules\Sites\Catalogue\RentalVariants;
use App\Modules\Sites\Support\StorefrontUrl;
use Carbon\CarbonImmutable;

/**
 * P-341: what the cart page shows, as plain arrays for the view.
 *
 * Every number comes from the same two places the product page's calculator reads (P-340): the
 * arithmetic from {@see RentalQuote}, the deposit from {@see CardPrices} - the order's own rule (P-464,
 * {@see ProductDeposit}), per unit; a line's deposit is that times the quantity, as legacy summed `deposit_price * quantity`.
 * The period is written by {@see ShopTime::span()} (P-281: one spelling of a pair of dates), in the
 * `year_once` format fixed here - `04.03 — 07.03.2031`: the storefront does not follow the admin's
 * choice of format, whose word forms are Ukrainian. There is no formula here. Money is whole hryvnias.
 *
 * Rent and deposit stay two numbers, in a line and in the totals: the customer pays the rent and
 * leaves the deposit, which comes back. Nothing here asks whether the gear is free (ADR 0010):
 * `AvailabilityStaysBehindTheBackendTest` walks this page with a full cart.
 */
final class CartPage
{
    /** @var list<array<string, mixed>>|null */
    private ?array $lines = null;

    public function __construct(private readonly CartStore $store, private readonly string $locale) {}

    /**
     * A line whose product has been unpublished, deleted or (P-482) is not rented out is not shown: there is
     * no page to link and no tariff to price.
     *
     * @return list<array{id: string, name: string, url: string, image: mixed, period: string, days: int, weekend: bool, quantity: int, unit: int|float, total: int|float, depositUnit: int, deposit: int|float, product: CatalogueProduct}>
     */
    public function lines(): array
    {
        if ($this->lines !== null) {
            return $this->lines;
        }

        $stored = $this->store->all();
        $products = CatalogueProduct::query()
            ->with(['translations', 'images', 'tariff.tiers', 'variants'])
            ->where('is_published', true)
            ->where('is_rentable', true)
            ->whereIn('id', array_values(array_unique(array_column($stored, 'product'))))
            ->get()->keyBy('id');

        $lines = [];
        foreach ($stored as $id => $line) {
            $product = $products->get($line['product']);
            if ($product === null) {
                continue;
            }
            $quote = RentalQuote::for(
                $product,
                CarbonImmutable::createFromFormat('!Y-m-d', $line['from']),
                CarbonImmutable::createFromFormat('!Y-m-d', $line['to']),
                (float) $line['quantity'],
            );
            $depositUnit = CardPrices::of($product)['deposit'] ?? 0;

            $lines[] = [
                'id' => (string) $id,
                // P-448: deliberately the page's rental name ("Прокат тримісного намету ..."), NOT itemName(): this is the
                // RENTAL cart, and it shows what the person chose on the rental page. Only the sale cart
                // (SaleCartPage) shows the plain name of the thing. Not an oversight; do not "fix" it.
                'name' => (new ProductPage($product, $this->locale))->name(),
                'url' => StorefrontUrl::catalogue($this->locale, 'product', $product->slug),
                'image' => $product->images->first(),
                'period' => ShopTime::span($line['from'], $line['to'], RentalShopSetting::TERM_YEAR_ONCE),
                // P-493: the cart's item cell says the two dates separately, as production does («Берете»,
                // «Здаєте»), and each is a whole date. Same formatter, asked for one day: `span` of a day
                // with itself is that day (ShopTime's own rule), so there is no second way to write a date.
                // P-494: the variant the visitor chose, and its label by the ONE assembler (P-40). A line
                // stored before that card has no variant and simply shows no label.
                'variant' => $line['variant'] ?? null,
                'variantLabel' => RentalVariants::label($line['variant'] ?? null, $this->locale),
                // P-628: the dates as a FIELD reads them - `Y-m-d`, not the sentence a person reads. The
                // editor in the card needs the one, the card's own line needs the other, and working the
                // first back out of the second is how a date gets lost in a format.
                'fromDate' => $line['from'],
                'toDate' => $line['to'],
                'pickup' => ShopTime::span($line['from'], $line['from']),
                'return' => ShopTime::span($line['to'], $line['to']),
                'days' => $quote->billedDays,
                'weekend' => $quote->weekend,
                'quantity' => $line['quantity'],
                'unit' => self::whole($quote->unitPrice),
                'total' => self::whole($quote->totalPrice),
                'depositUnit' => $depositUnit,
                'deposit' => $depositUnit * $line['quantity'],
                // P-603: whether this line goes with the next order. A line nobody has unticked is ticked.
                'ticked' => $this->store->selection()->isTicked((string) $id),
                'product' => $product,
            ];
        }

        return $this->lines = $lines;
    }

    /**
     * Two numbers, never added together: what the customer pays and what the customer leaves.
     *
     * P-603: of the TICKED lines. An unticked line stays in the cart and is not in this order, so counting
     * it would promise a sum nobody is about to be asked for.
     *
     * @return array{rent: int|float, deposit: int|float}
     */
    public function totals(): array
    {
        return [
            'rent' => array_sum(array_column($this->ticked(), 'total')),
            'deposit' => array_sum(array_column($this->ticked(), 'deposit')),
        ];
    }

    /**
     * P-603: the lines the next order takes. The page still SHOWS the others - they are in the cart, and
     * the visitor keeps them on purpose - so this is a second reading of the same list, not a filter of it.
     *
     * @return list<array<string, mixed>>
     */
    public function ticked(): array
    {
        return array_values(array_filter($this->lines(), fn (array $line) => $line['ticked'] === true));
    }

    /**
     * ADR 0010: "also fits" cards, the products tied by hand to the products in the cart (P-339), shown
     * whenever there are any. WHETHER there are depends on the data - the links and which products
     * are already in the cart - and on nothing about the park; a block that appeared only for gear
     * that is busy would be the leak.
     *
     * @return list<array<string, mixed>> listing cards, cross links first, the product itself never repeated
     */
    public function suggestions(): array
    {
        $inCart = array_map(fn (array $line) => $line['url'], $this->lines());
        $cards = [];

        foreach ($this->lines() as $line) {
            $related = (new ProductPage($line['product'], $this->locale))->related();
            foreach ([...$related['cross'], ...$related['up']] as $card) {
                if (! in_array($card['url'], $inCart, true) && ! isset($cards[$card['url']])) {
                    $cards[$card['url']] = $card;
                }
            }
        }

        return array_slice(array_values($cards), 0, ProductPage::RELATED_LIMIT);
    }

    private static function whole(float $money): int|float
    {
        $rounded = round($money);

        return abs($rounded) < 1e15 ? (int) $rounded : $rounded;
    }
}
