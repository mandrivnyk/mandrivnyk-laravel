<?php

namespace App\Modules\Orders\Filament;

use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Filament\ClientSearch;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Labels\ProductNameLabel;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Deposit\ProductDeposit;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * P-86: what the order-creation form shows next to the fields. Reads the same
 * {@see RentalQuote} and {@see BookingConflicts} the operation uses and does
 * no arithmetic of its own; this class only formats.
 */
final class OrderFormPresenter
{
    /** P-680: the former NOT_PRICED, CONFLICT_HINT and NEW_CLIENT_TWIN constants are inline `__()` now: a constant cannot call it. */
    private static function bookingStatus(string $value): string
    {
        return match ($value) {
            'request' => __('заявка'),
            'verbal' => __('підтверджено по телефону'),
            'paid' => __('оплачена бронь'),
            'issued' => __('видано'),
            'returned' => __('здано'),
            'cancelled' => __('скасовано'),
            default => $value,
        };
    }

    /** P-175: what the match was, said per twin. */
    public const TWIN_BY_KEY = 'збіг за останніми дев’ятьма цифрами';

    public const TWIN_BY_TEXT = 'збіг за записом номера';

    /** @return array<int, string> id => "Name, phone" */
    public static function clientOptions(string $search): array
    {
        return ClientSearch::apply(Client::query(), $search)
            ->orderBy('name')->orderBy('id')->limit(50)->get()
            ->mapWithKeys(fn (Client $c): array => [$c->id => self::clientLabel($c)])->all();
    }

    public static function clientLabel(Client $client): string
    {
        return trim(($client->name ?: __('без імені')).($client->phone ? ', '.$client->phone : ''));
    }

    /** @return array<int, string> id => name */
    public static function productOptions(string $search): array
    {
        $search = trim($search);

        return CatalogueProduct::query()
            ->with('translations')
            ->where('is_rentable', true)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('slug', 'like', "%{$search}%")
                ->orWhereHas('translations', fn ($t) => $t->where('name', 'like', "%{$search}%"))))
            ->orderBy('id')->limit(50)->get()
            ->mapWithKeys(fn (CatalogueProduct $p): array => [$p->id => self::productName($p)])->all();
    }

    public static function productName(CatalogueProduct $product): string
    {
        return ProductNameLabel::of($product);
    }

    public static function twinNote(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        $twins = ClientSearch::apply(Client::query(), $phone)->orderBy('id')->limit(3)->get();

        return $twins->isEmpty()
            ? null
            : sprintf(__('Клієнт зі схожим телефоном уже є: %s. Можливо, варто вибрати його, а не заводити нового.'), $twins->map(fn (Client $c) => self::clientLabel($c).' ('.self::twinReason($c, $phone).')')->implode('; '));
    }

    /** P-175: by the key when the last nine digits agree, else by the written number. */
    private static function twinReason(Client $twin, string $phone): string
    {
        $key = PhoneKey::of($phone);

        return $key !== null && $twin->phone_key === $key ? __(self::TWIN_BY_KEY) : __(self::TWIN_BY_TEXT);
    }

    /**
     * One form line, or null while it is incomplete or its dates are not dates.
     *
     * P-149: `deposit` is the line's deposit by today's rule (unit times quantity) and
     * `deposit_note` says what was taken when the base variant has no price.
     *
     * P-152: a line that is already saved (`$itemId` of the order `$exceptOrderId`) and is
     * still as saved (same product, quantity and dates) shows the deposit WRITTEN in its
     * booking, not today's rule; saving such a line leaves its deposit alone
     * (`EditOrder::writeLines`). `deposit_stored` says so, and `deposit_today` carries
     * what today's rule would give, only when it differs. A new or changed line shows
     * today's rule, which is what saving will write.
     *
     * @return array{billed_days: int, weekend: bool, unit: string, total: string, not_priced: bool, conflicts: list<string>, lost: array{product_id: int, from: string, to: string, quantity: int, key: string}, total_raw: float, deposit: ?string, deposit_raw: ?float, deposit_note: ?string, deposit_stored: bool, deposit_today: ?string, deposit_today_raw: ?float}|null
     */
    public static function line(mixed $productId, mixed $from, mixed $to, mixed $quantity, ?int $exceptOrderId = null, mixed $itemId = null): ?array
    {
        $quantity = (int) $quantity;
        if (! $productId || ! $from || ! $to || $quantity < 1) {
            return null;
        }

        try {
            $fromDate = CarbonImmutable::parse($from)->startOfDay();
            $toDate = CarbonImmutable::parse($to)->startOfDay();
        } catch (Throwable) {
            return null;
        }
        if ($toDate->lt($fromDate)) {
            return null;
        }

        $product = CatalogueProduct::query()->with(['tariff', 'variants'])->find((int) $productId);
        if ($product === null) {
            return null;
        }

        $quote = RentalQuote::for($product, $fromDate, $toDate, (float) $quantity);
        $conflicts = (new BookingConflicts)->find($product->id, $fromDate, $toDate, $exceptOrderId);
        $rule = RentalShopSetting::current()->depositRule();
        $deposit = ProductDeposit::for($product, $rule);
        $depositRaw = $deposit->forQuantity($quantity);
        $todayRaw = $depositRaw;
        $note = $deposit->note();
        $stored = false;
        $differs = false;

        $saved = self::savedLine($exceptOrderId, $itemId, $product->id, $quantity, $fromDate, $toDate);

        if ($saved !== null) {
            $stored = true;
            $depositRaw = $saved->deposit_amount === null ? null : round((float) $saved->deposit_amount, 2);
            $differs = $depositRaw !== $todayRaw;
            $note = __('Застава позиції збережена: це число записане в замовленні.');
        }

        return [
            'billed_days' => $quote->billedDays,
            'weekend' => $quote->weekend,
            'unit' => (string) OrderCardPresenter::money($quote->unitPrice),
            'total' => (string) OrderCardPresenter::money($quote->totalPrice),
            'not_priced' => ! $quote->isPriced(),
            'conflicts' => self::conflictLines($conflicts),
            'lost' => ['product_id' => $product->id, 'from' => $fromDate->toDateString(), 'to' => $toDate->toDateString(), 'quantity' => $quantity, 'key' => self::lostKey($product->id, $fromDate->toDateString(), $toDate->toDateString(), $quantity)],
            'total_raw' => $quote->totalPrice,
            'deposit' => OrderCardPresenter::money($depositRaw),
            'deposit_raw' => $depositRaw,
            'deposit_note' => $note,
            'deposit_stored' => $stored,
            'deposit_today' => $differs ? (OrderCardPresenter::money($todayRaw) ?? __('невідомо')) : null,
            'deposit_today_raw' => $todayRaw,
        ];
    }

    /**
     * P-239: the warning for a saved line whose booking is in the fleet, null for every other line.
     * One query; the words and the meaning of "in the fleet" live in OrderEditRefused and RentalBooking.
     */
    public static function fleetWarning(?int $orderId, mixed $itemId): ?string
    {
        if ($orderId === null || $itemId === null || $itemId === '') {
            return null;
        }

        $inFleet = RentalBooking::query()->inFleet()
            ->whereIn('id', OrderItem::query()->where('order_id', $orderId)->whereKey((int) $itemId)->select('rental_booking_id'))
            ->exists();

        return $inFleet ? __(OrderEditRefused::fleetWarning()) : null;
    }

    /**
     * P-194: what the "write down as lost demand" button of a line sends, and how the page remembers
     * that this very request is already written down. Reading it writes nothing.
     */
    public static function lostKey(int $productId, string $from, string $to, int $quantity): string
    {
        return "{$productId}|{$from}|{$to}|{$quantity}";
    }

    /** The booking of a saved line of the order, when the form still has it exactly as saved; null otherwise. */
    private static function savedLine(?int $orderId, mixed $itemId, int $productId, int $quantity, CarbonImmutable $from, CarbonImmutable $to): ?RentalBooking
    {
        if ($orderId === null || $itemId === null || $itemId === '') {
            return null;
        }

        $item = OrderItem::query()->with('rentalBooking')
            ->where('order_id', $orderId)->where('kind', OrderItemKind::Rental->value)->find((int) $itemId);
        $booking = $item?->rentalBooking;

        if ($item === null || $booking === null
            || (int) $item->catalogue_product_id !== $productId
            || (int) $item->quantity !== $quantity
            || $booking->date_from->toDateString() !== $from->toDateString()
            || $booking->date_to->toDateString() !== $to->toDateString()) {
            return null;
        }

        return $booking;
    }

    /** @return list<string> */
    public static function conflictLines(Collection $bookings): array
    {
        return $bookings->map(fn ($b): string => sprintf(
            __('%s, %d шт., замовлення №%d, %s'),
            ShopTime::span($b->date_from, $b->date_to),
            $b->quantity,
            $b->order_id,
            self::bookingStatus($b->status->value),
        ))->all();
    }

    /** @param  iterable<array<string, mixed>>  $items */
    public static function orderTotal(iterable $items, ?int $exceptOrderId = null): string
    {
        $sum = 0.0;
        foreach ($items as $item) {
            $line = self::line($item['product_id'] ?? null, $item['date_from'] ?? null, $item['date_to'] ?? null, $item['quantity'] ?? null, $exceptOrderId);
            $sum += $line['total_raw'] ?? 0.0;
        }

        return (string) OrderCardPresenter::money($sum);
    }

    /**
     * P-149: the lines of the form as the deposit block reads them.
     *
     * @param  iterable<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function depositLines(iterable $items, ?int $exceptOrderId = null): array
    {
        $out = [];
        foreach ($items as $item) {
            $line = self::line($item['product_id'] ?? null, $item['date_from'] ?? null, $item['date_to'] ?? null, $item['quantity'] ?? null, $exceptOrderId, $item['item_id'] ?? null);
            if ($line !== null) {
                $out[] = $line;
            }
        }

        return $out;
    }
}
