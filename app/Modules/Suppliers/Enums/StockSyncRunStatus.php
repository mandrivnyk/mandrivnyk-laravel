<?php

namespace App\Modules\Suppliers\Enums;

/** P-485: the state of a run - the legacy's `status` column ('running' at the start, then 'done' or 'failed'). */
enum StockSyncRunStatus: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
