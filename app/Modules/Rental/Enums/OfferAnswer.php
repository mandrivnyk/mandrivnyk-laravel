<?php

namespace App\Modules\Rental\Enums;

/** P-183: what the client said to an offer of other gear. `varchar(16)`, never a database enum (P-35). */
enum OfferAnswer: string
{
    case Accepted = 'accepted';
    case Declined = 'declined';
}
