<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\UsedForSale;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Sites\Support\StorefrontUrl;

/**
 * P-447: what the cart page and the checkout show of the used pieces to buy, as plain arrays. The price is the
 * variant's own, in whole hryvnias; there is nothing to compute (no days, no deposit). A piece whose product has been
 * unpublished or which is no longer for sale since it was added is not shown, as a rental line of an unpublished
 * product is not (see {@see CartPage::lines()}).
 */
final class SaleCartPage
{
    /** @var list<array<string, mixed>>|null */
    private ?array $lines = null;

    /**
     * P-614: the things whose quantity the page had to bring down, because the stock fell under it since it was
     * asked for. The cart says this out loud: a number that changed by itself, with nothing said, is the one
     * thing a visitor cannot forgive a shop for.
     *
     * @var list<string>
     */
    private array $trimmed = [];

    public function __construct(private readonly SaleCartStore $store, private readonly string $locale) {}

    /** @return list<array{id: int, new: bool, name: string, url: string, image: mixed, price: int|float, quantity: int, limit: int, total: int|float}> */
    public function lines(): array
    {
        if ($this->lines !== null) {
            return $this->lines;
        }

        $wanted = $this->store->quantities();
        $ids = array_keys($wanted);
        $variants = $ids === [] ? collect() : CatalogueProductVariant::query()
            ->with(['product' => fn ($q) => $q->where('is_published', true)->with(['translations', 'images'])])
            ->whereIn('id', $ids)->get()->keyBy('id');

        $lines = [];
        foreach ($ids as $id) {
            $variant = $variants->get($id);
            if ($variant === null || $variant->product === null) {
                continue;
            }
            // P-483: a new variant is shown while it is on offer, has something left and its price is sane - the same three
            // questions the order asks under its lock. What it asks there is the truth; this is only what is shown.
            $new = $variant->condition === VariantCondition::New;
            // P-614: what is left is read ONCE and used twice - for the question «is there any» and for the
            // ceiling of the stepper. Asking it twice is not merely wasteful: `availableOf` reads `order_items`,
            // and `BuyNewTest` takes the stock away on the Nth such read to stage a race. A second read per line
            // moves that moment and the staged race happens somewhere else entirely.
            $left = $new ? NewForSale::availableOf($variant) : 1;
            if ($new ? ! (NewForSale::isOffered($variant) && NewForSale::priceIsSane($variant, $variant->product) && $left > 0) : ! UsedForSale::isOffered($variant)) {
                continue;
            }
            // P-614: a new variant is stock, so it has a ceiling and a quantity; a used piece is ONE object in a
            // shed, and «two of it» means nothing. The ceiling is read here as well as under the order's lock,
            // because the page must not offer a number the order would then refuse.
            $limit = $left;
            $asked = max(1, $wanted[$id] ?? 1);
            $quantity = max(1, min($limit, $asked));
            if ($quantity < $asked) {
                $this->trimmed[] = $new ? NewForSale::lineName($variant, $this->locale) : OrderLineParser::itemNameSnapshot($variant->product, $this->locale);
            }
            $price = (int) round((float) $variant->price);
            $lines[] = [
                'id' => $id,
                'new' => $new,
                'quantity' => $quantity,
                'limit' => $limit,
                'total' => $price * $quantity,
                // P-448: the name of the thing, with the same fallback the order line remembers; the cart and the
                // order must not read differently (BuyUsedTest compares the two sources).
                'name' => $new ? NewForSale::lineName($variant, $this->locale) : OrderLineParser::itemNameSnapshot($variant->product, $this->locale),
                'url' => StorefrontUrl::catalogue($this->locale, 'product', $variant->product->slug),
                'image' => $variant->product->images->first(),
                'price' => $price,
                // P-603: whether this piece goes with the next order. One nobody unticked is ticked.
                'ticked' => $this->store->selection()->isPieceTicked($id),
            ];
        }

        return $this->lines = $lines;
    }

    /**
     * P-614: the names of the things whose quantity came down with the stock, read AFTER the lines.
     *
     * @return list<string>
     */
    public function trimmed(): array
    {
        $this->lines();

        return $this->trimmed;
    }

    /** 'used', 'new' or 'mixed': what the cart's purchase block calls itself (the heading and the note). */
    public function kind(): string
    {
        $new = array_column($this->lines(), 'new');

        return in_array(true, $new, true) ? (in_array(false, $new, true) ? 'mixed' : 'new') : 'used';
    }

    /** P-603: of the TICKED pieces - what this order will be asked for, not what the cart holds. */
    public function total(): int|float
    {
        return array_sum(array_column($this->ticked(), 'total'));
    }

    /**
     * P-603: the pieces the next order takes; the unticked ones stay in the cart.
     *
     * @return list<array<string, mixed>>
     */
    public function ticked(): array
    {
        return array_values(array_filter($this->lines(), fn (array $line) => $line['ticked'] === true));
    }

    /** @return list<int> what the order is asked to hold */
    public function variantIds(): array
    {
        return array_column($this->ticked(), 'id');
    }

    /**
     * P-614: how many of each the order is asked for. A used piece is always one.
     *
     * @return array<int, int>
     */
    public function orderedQuantities(): array
    {
        return array_column($this->ticked(), 'quantity', 'id');
    }
}
