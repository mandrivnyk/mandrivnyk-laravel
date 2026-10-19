<?php

namespace App\Modules\Orders\Messaging;

/**
 * P-382: where the telling of one recipient stands. What is known is only whether the CALL threw, never whether
 * the person read it, so `Handed` is "the call did not throw" and is not called delivery.
 */
enum NoticeState: string
{
    /** Promised when the order was written; the telling has not been done. Left standing, it is "not tried". */
    case Pending = 'pending';

    /** At least one channel took the notice and no channel threw. */
    case Handed = 'handed';

    /** A channel tried and threw. */
    case Failed = 'failed';

    /** Nobody was tried: no channel is for this recipient (no token, no address). */
    case Unserved = 'unserved';
}
