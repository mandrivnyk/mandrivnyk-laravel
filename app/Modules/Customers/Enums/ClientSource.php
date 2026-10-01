<?php

namespace App\Modules\Customers\Enums;

/** Legacy site a client or a legacy contact comes from (docs/architecture/clients-schema.md). */
enum ClientSource: string
{
    case Prokat = 'prokat';
    case Shop = 'shop';
}
