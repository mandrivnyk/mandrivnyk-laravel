<?php

use App\Modules\Orders\Messaging\MailChannel;
use App\Modules\Orders\Messaging\TelegramChannel;

return [

    /*
    | P-376: who is told about an order, and how. Each class implements
    | App\Modules\Orders\Messaging\Channel; the place that sends (OrderNotifier) knows none of them by name.
    | A third channel is a class and a line here. SMS is deliberately not among them.
    */
    'channels' => [
        MailChannel::class,
        TelegramChannel::class,
    ],

];
