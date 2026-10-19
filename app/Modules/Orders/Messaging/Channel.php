<?php

namespace App\Modules\Orders\Messaging;

/**
 * P-376: the seam. A channel is one way of reaching a person: e-mail, Telegram, one day SMS. It is handed a
 * {@see Notice} and either serves it or says it does not (returns false: not its recipient, no address, not
 * configured). A channel that tries and fails THROWS; the {@see OrderNotifier} that calls it catches, so a
 * channel never needs to know that the order must not suffer for its fault (ADR 0010).
 *
 * Adding a channel is one class implementing this, and one line in `config/orders.php` (`channels`). The place
 * that sends ({@see OrderNotifier}) is not touched. SMS is not written: legacy had text for it and never a
 * provider, and the decision to pay for a third channel is made after launch, with a number.
 */
interface Channel
{
    /** A short word for the journal and the log; never an address and never a key. */
    public function name(): string;

    /** @return bool true when the notice was handed on, false when this channel has nothing to do with it */
    public function deliver(Notice $notice): bool;
}
