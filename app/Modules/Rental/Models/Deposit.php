<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Actions\WithholdDeposit;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Застава: життєвий цикл" (ADR 0015).
 *
 * P-168: rows are written only by {@see TakeDeposit},
 * {@see ReturnDeposit} and
 * {@see WithholdDeposit}, each with an order event of an
 * actor (ADR 0013). There is no full card number and no document number anywhere on this model.
 *
 * The one rule enforced here: a document deposit cannot be partly withheld
 * (ADR 0015, point 4). A column constraint cannot say "withheld_* must be
 * empty when kind = document" without a CHECK that the schema document does
 * not list, so it is checked on save instead.
 */
#[Fillable([
    'order_id', 'kind', 'status', 'expected_amount',
    'held_amount', 'held_at', 'held_by',
    'returned_amount', 'returned_at', 'returned_by',
    'withheld_amount', 'withheld_reason', 'withheld_fleet_unit_id',
    'document_kind', 'card_mask', 'card_token', 'provider_operation_id',
])]
class Deposit extends Model
{
    protected static function booted(): void
    {
        static::saving(function (Deposit $deposit): void {
            if ($deposit->kind !== DepositKind::Document) {
                return;
            }

            $partlyWithheld = in_array($deposit->status, [DepositStatus::PartiallyReturned, DepositStatus::Withheld], true)
                || $deposit->withheld_amount !== null
                || $deposit->withheld_reason !== null
                || $deposit->withheld_fleet_unit_id !== null;

            if ($partlyWithheld) {
                throw new DomainException('A document deposit has only two states, held and returned; it cannot be withheld, even partly (ADR 0015).');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'kind' => DepositKind::class,
            'status' => DepositStatus::class,
            'expected_amount' => 'decimal:2',
            'held_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'withheld_amount' => 'decimal:2',
            'held_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function heldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'held_by');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function withheldFleetUnit(): BelongsTo
    {
        return $this->belongsTo(FleetUnit::class, 'withheld_fleet_unit_id');
    }
}
