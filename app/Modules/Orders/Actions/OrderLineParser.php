<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Labels\ProductNameLabel;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Pricing\RentalQuote;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One rental line of an order, read and priced: the single place both
 * {@see CreateOrder} (P-86) and {@see EditOrder} (P-132) turn
 * `['product_id', 'date_from', 'date_to', 'quantity']` into a product, dates
 * and a {@see RentalQuote}. Moved out of CreateOrder unchanged so that editing
 * cannot price a line any other way than creating does.
 */
final class OrderLineParser
{
    /** @return array{product: CatalogueProduct, from: CarbonImmutable, to: CarbonImmutable, quantity: int, quote: RentalQuote} */
    public static function parse(array $line): array
    {
        $product = CatalogueProduct::query()->with('tariff')->findOrFail((int) $line['product_id']);
        $from = CarbonImmutable::parse($line['date_from'])->startOfDay();
        $to = CarbonImmutable::parse($line['date_to'])->startOfDay();
        $quantity = (int) $line['quantity'];

        if ($to->lt($from)) {
            throw new InvalidArgumentException('The return date is before the pickup date.');
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity is at least 1.');
        }

        // P-87: refused before anything is written; no zero-priced line is ever stored.
        if (! $product->is_rentable) {
            throw OrderLineRefused::notRentable(ProductNameLabel::of($product));
        }
        $quote = RentalQuote::for($product, $from, $to, (float) $quantity);
        if (! $quote->isPriced()) {
            throw OrderLineRefused::noTariff(ProductNameLabel::of($product));
        }

        return ['product' => $product, 'from' => $from, 'to' => $to, 'quantity' => $quantity, 'quote' => $quote];
    }

    /**
     * P-435: the name a line remembers, in the language the order was placed in (`orders.locale`, P-376), so the buyer's
     * cabinet shows the name of the page he ordered from. That language first, then the other of ru/uk, then the slug.
     * With no language (an order a manager types: the admin screens read ru first, and so does the snapshot) the old
     * order stays: ru, then uk. The snapshot still is one: it is written once and survives the product going away.
     */
    public static function nameSnapshot(CatalogueProduct $product, ?string $locale = null): string
    {
        $product->loadMissing('translations');

        $order = in_array($locale, ['ru', 'uk'], true) ? [$locale, $locale === 'uk' ? 'ru' : 'uk'] : ['ru', 'uk'];

        return $product->translations->firstWhere('locale', $order[0])?->name
            ?? $product->translations->firstWhere('locale', $order[1])?->name
            ?? $product->slug;
    }
}
