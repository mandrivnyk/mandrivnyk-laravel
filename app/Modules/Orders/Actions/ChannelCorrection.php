<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Enums\OrderChannel;

/**
 * P-223: what the manager says the channel of an order of ours is. A wrapper, because
 * "leave the channel alone" (no wrapper passed) and "it is not known" (`to` is null,
 * P-221) are two different answers, and a bare nullable argument could not tell them apart.
 */
final class ChannelCorrection
{
    public function __construct(public readonly ?OrderChannel $to = null) {}
}
