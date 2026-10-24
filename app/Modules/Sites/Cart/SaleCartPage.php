<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Orders\Sale\UsedForSale;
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

    public function __construct(private readonly SaleCartStore $store, private readonly string $locale) {}

    /** @return list<array{id: int, name: string, url: string, image: mixed, price: int|float}> */
    public function lines(): array
    {
        if ($this->lines !== null) {
            return $this->lines;
        }

        $ids = $this->store->all();
        $variants = $ids === [] ? collect() : CatalogueProductVariant::query()
            ->with(['product' => fn ($q) => $q->where('is_published', true)->with(['translations', 'images'])])
            ->whereIn('id', $ids)->get()->keyBy('id');

        $lines = [];
        foreach ($ids as $id) {
            $variant = $variants->get($id);
            if ($variant === null || $variant->product === null || ! UsedForSale::isOffered($variant)) {
                continue;
            }
            $lines[] = [
                'id' => $id,
                // P-448: the name of the thing, with the same fallback the order line remembers; the cart and the
                // order must not read differently (BuyUsedTest compares the two sources).
                'name' => OrderLineParser::itemNameSnapshot($variant->product, $this->locale),
                'url' => StorefrontUrl::catalogue($this->locale, 'product', $variant->product->slug),
                'image' => $variant->product->images->first(),
                'price' => (int) round((float) $variant->price),
            ];
        }

        return $this->lines = $lines;
    }

    public function total(): int|float
    {
        return array_sum(array_column($this->lines(), 'price'));
    }

    /** @return list<int> what the order is asked to hold */
    public function variantIds(): array
    {
        return array_column($this->lines(), 'id');
    }
}
