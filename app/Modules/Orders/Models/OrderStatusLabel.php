<?php

namespace App\Modules\Orders\Models;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\OrderStatusesAreFixed;
use App\Modules\Orders\Labels\OrderStatusLabels;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-91-editable-statuses.md: the caption of one `OrderStatus` code.
 * `code` is not fillable and cannot change; a row exists only for a code the
 * enum has, and is never deleted. Nothing but the screens reads this model.
 */
#[Fillable(['name_uk', 'name_ru', 'color', 'icon', 'sort_order'])]
class OrderStatusLabel extends Model
{
    protected $table = 'order_status_labels';

    protected static function booted(): void
    {
        static::creating(function (self $label): void {
            if (OrderStatus::tryFrom((string) $label->getAttribute('code')) === null) {
                throw OrderStatusesAreFixed::make();
            }
        });

        static::updating(function (self $label): void {
            if ($label->isDirty('code')) {
                throw OrderStatusesAreFixed::make();
            }
        });

        static::deleting(function (): void {
            throw OrderStatusesAreFixed::make();
        });

        static::saved(fn () => app(OrderStatusLabels::class)->forget());
    }
}
