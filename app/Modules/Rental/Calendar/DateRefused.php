<?php

namespace App\Modules\Rental\Calendar;

/**
 * P-454: `auto_correct_dates` is off and the dates break a rule: the visitor is told why instead of the dates being moved.
 * `$reason` is a key of `sites.calculator.*` (`past_rejected`, `weekend_rejected`, `schedule_rejected`).
 */
final class DateRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
