<?php

namespace App\Modules\Suppliers\Enums;

/** P-485: how the supplier's source is entered - the legacy's `AUTH_NONE|BASIC|FORM` (policy class, lines 18-20). */
enum StockSyncAuth: string
{
    case None = 'none';
    case Basic = 'basic';
    case Form = 'form';
}
