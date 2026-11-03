<?php

namespace App\Modules\Sites\Cart;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\ShopTime;
use App\Modules\Sites\Catalogue\ProductPage;
use App\Modules\Sites\Catalogue\RentalVariants;

/**
 * P-604: what a shared link holds, in words, so the page that asks «replace or add?» can show it first.
 *
 * It prices nothing and asks nothing of the park (ADR 0010): a name, a period, a quantity - the three
 * things the visitor needs to recognise the set as the one a friend sent. What is gone from the shop
 * simply is not in the list, which is the same silence the cart itself keeps (P-482, P-507).
 */
final class CartSnapshotPage
{
    /** @param array{rentals: list<array<string, mixed>>, pieces: list<int>} $set */
    public function __construct(private readonly array $set, private readonly string $locale) {}

    /** @return list<array{name: string, period: string|null, quantity: int|null}> */
    public function lines(): array
    {
        $products = CatalogueProduct::query()
            ->whereIn('id', array_column($this->set['rentals'], 'product'))
            ->where('is_published', true)->where('is_rentable', true)
            ->with('translations')->get()->keyBy('id');

        $lines = [];
        foreach ($this->set['rentals'] as $line) {
            $product = $products->get($line['product']);
            if ($product === null) {
                continue;
            }
            $label = RentalVariants::label($line['variant'], $this->locale);
            $lines[] = [
                'name' => (new ProductPage($product, $this->locale))->name().($label === null ? '' : ' — '.$label),
                'period' => ShopTime::span($line['from'], $line['to']),
                'quantity' => (int) $line['quantity'],
            ];
        }

        $variants = $this->set['pieces'] === [] ? collect() : CatalogueProductVariant::query()
            ->whereIn('id', $this->set['pieces'])
            ->with(['product' => fn ($q) => $q->where('is_published', true)->with('translations')])
            ->get();
        foreach ($variants as $variant) {
            if ($variant->product === null) {
                continue;
            }
            $lines[] = [
                'name' => (new ProductPage($variant->product, $this->locale))->name(),
                'period' => null,
                'quantity' => null,
            ];
        }

        return $lines;
    }
}
