<?php

namespace App\Modules\Orders\Messaging;

use App\Modules\Orders\Models\Order;

/** P-376: what a channel is handed: one moment of one order, for one recipient, in the language of the order. */
final class Notice
{
    public function __construct(
        public readonly OrderMoment $moment,
        public readonly Recipient $recipient,
        public readonly Order $order,
        public readonly string $locale,
    ) {}
}
