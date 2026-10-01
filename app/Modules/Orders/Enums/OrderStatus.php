<?php

namespace App\Modules\Orders\Enums;

/**
 * docs/architecture/order-schema.md, ADR 0010 with the `processing` addendum:
 * request -> processing -> verbal (УБ) -> paid (ОБ) -> issued (З) / shipped (НП)
 * -> returned (С). Only names the values; the ladder rules live elsewhere.
 * The document gives the abbreviations, not the English codes: the codes for
 * the first five reuse BookingStatus, `processing` and `shipped` are the
 * document's own words.
 */
enum OrderStatus: string
{
    case Request = 'request';
    case Processing = 'processing';
    case Verbal = 'verbal';
    case Paid = 'paid';
    case Issued = 'issued';
    case Shipped = 'shipped';
    case Returned = 'returned';
}
