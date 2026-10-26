<?php

namespace App\Modules\Suppliers\Enums;

/** P-485: a run either shows what WOULD change or changes it - the legacy's `mode` column ('preview'|'import'). */
enum StockSyncRunMode: string
{
    case Preview = 'preview';
    case Import = 'import';
}
