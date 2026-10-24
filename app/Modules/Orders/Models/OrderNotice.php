<?php

namespace App\Modules\Orders\Models;

use App\Modules\Orders\Messaging\NoticeState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** P-382: the recorded state of telling one recipient about one moment of an order. See the NoticeLedger. */
#[Fillable(['order_id', 'customer_account_id', 'moment', 'recipient', 'state', 'channel', 'failure', 'created_at', 'settled_at'])]
class OrderNotice extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['state' => NoticeState::class, 'created_at' => 'datetime', 'settled_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
