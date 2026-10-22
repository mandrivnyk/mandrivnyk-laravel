<?php

namespace App\Modules\Customers\Claim;

use App\Modules\Orders\Numbering\OrderNumber;
use Illuminate\Support\Facades\DB;

/**
 * P-430 / ADR 0036: the FACT a claimant names about the history on a number. Two shapes, either or both:
 *
 *   order   the number of an order on this phone number (as the receipt shows it: `#1002050`, `1002050` or `2050`);
 *   item + month   something taken in ONE order on this number (a fragment of the product name, at least
 *                  {@see self::ITEM_MIN} characters) and the month it falls in (the month the booking starts or ends, or
 *                  the month the order was placed). Item and month come as a pair and must hit the same order.
 *
 * Whatever is given must be true: a right order number does not excuse a wrong item.
 *
 * WHAT THIS PROVES, said plainly so nobody reads more into it: that the claimant PARTICIPATED in an order on this
 * number (knows what was taken and when, or holds the order number) -- NOT that the number is theirs (P-422, ADR 0036).
 * A relative, a colleague who booked for them, or anyone who has seen the receipt knows the same. The proof exists to
 * stop the targeted try ("I know her number, show me what she rented"), which a bare number could not stop; only an SMS
 * code would prove the number itself, and that is the owner's decision, not made here.
 *
 * WHY these two shapes (measured 2026-10-22 on the 1 418 numbers that carry exactly one client row, 1 248 orders): the
 * order number exists on 1 239 of them (nine have none), a named rental/sale item on 1 247, and every order has the
 * date it was placed; so the two shapes together leave NO order out of reach (0 of 1 248), where the number alone would
 * cut off 9 and dates alone 60.
 */
final class ClaimProof
{
    /** Shorter than this a fragment of a name matches half the catalogue ("нам") and proves nothing. */
    public const ITEM_MIN = 4;

    public function __construct(
        public readonly string $order = '',
        public readonly string $item = '',
        public readonly string $month = '',
    ) {}

    public static function fromInput(?string $order, ?string $item, ?string $month): self
    {
        return new self(trim((string) $order), trim((string) $item), trim((string) $month));
    }

    /** Nothing named at all: the number alone, which gives nothing. */
    public function isEmpty(): bool
    {
        return $this->order === '' && $this->item === '' && $this->month === '';
    }

    /** @return array<string, string> field => error code, empty when the shape is usable */
    public function shapeProblems(): array
    {
        if ($this->isEmpty()) {
            return ['fact' => 'fact_required'];
        }
        $problems = [];
        if ($this->order !== '' && OrderNumber::candidates($this->order) === []) {
            $problems['order'] = 'order';
        }
        if (($this->item === '') !== ($this->month === '')) {
            $problems['fact'] = 'fact_pair';
        }
        if ($this->item !== '' && mb_strlen($this->normal($this->item)) < self::ITEM_MIN) {
            $problems['item'] = 'item_short';
        }
        if ($this->month !== '' && $this->monthKey() === null) {
            $problems['month'] = 'month';
        }

        return $problems;
    }

    /** `06.2022`, `6.2022`, `06/2022`, `2022-06` all mean 2022-06; anything else is null. */
    public function monthKey(): ?string
    {
        $text = trim($this->month);
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $text, $m) === 1) {
            [$year, $month] = [$m[1], $m[2]];
        } elseif (preg_match('/^(\d{1,2})[.\/-](\d{4})$/', $text, $m) === 1) {
            [$month, $year] = [$m[1], $m[2]];
        } else {
            return null;
        }

        return (int) $month >= 1 && (int) $month <= 12 ? sprintf('%04d-%02d', (int) $year, (int) $month) : null;
    }

    /**
     * Whether every fact named is true of the history on this number: the orders of ALL client rows that carry `$phoneKey`
     * (not only the rows the class would hand over: the proof is of participation, and what is given stays with the
     * rule of P-422). A number with no orders proves nothing, so the caller cannot tell it from a wrong fact.
     */
    public function holdsOn(string $phoneKey): bool
    {
        if ($this->isEmpty() || $this->shapeProblems() !== []) {
            return false;
        }

        $orders = DB::table('orders as o')->join('clients as c', 'c.id', '=', 'o.customer_id')
            ->where('c.phone_key', $phoneKey)->select('o.id', 'o.number', 'o.created_at')->get();
        if ($orders->isEmpty()) {
            return false;
        }

        if ($this->order !== '') {
            $wanted = OrderNumber::candidates($this->order);
            if ($orders->whereIn('number', $wanted)->isEmpty()) {
                return false;
            }
        }

        if ($this->item === '') {
            return true;
        }

        $ids = $orders->pluck('id')->all();
        $months = [];
        foreach ($orders as $o) {
            $months[$o->id][] = substr((string) $o->created_at, 0, 7);
        }
        foreach (DB::table('rental_bookings')->whereIn('order_id', $ids)->select('order_id', 'date_from', 'date_to')->get() as $b) {
            foreach ([$b->date_from, $b->date_to] as $day) {
                if ($day !== null) {
                    $months[$b->order_id][] = substr((string) $day, 0, 7);
                }
            }
        }

        $needle = $this->normal($this->item);
        $month = (string) $this->monthKey();
        foreach (DB::table('order_items')->whereIn('order_id', $ids)->whereIn('kind', ['rental', 'sale'])->select('order_id', 'name_snapshot')->get() as $item) {
            if (str_contains($this->normal((string) $item->name_snapshot), $needle) && in_array($month, $months[$item->order_id] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    private function normal(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
