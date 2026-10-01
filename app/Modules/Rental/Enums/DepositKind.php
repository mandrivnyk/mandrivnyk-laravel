<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Застава: життєвий цикл" (ADR 0015):
 * what the client left. Cash plus a document is two rows, not one.
 */
enum DepositKind: string
{
    case Cash = 'cash';
    case Transfer = 'transfer';
    case Document = 'document';
}
