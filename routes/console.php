<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// P-343: the directory of Nova Poshta for the checkout, loaded at night - never while a page is answered.
// Without the key it fails and logs a reason code; the checkout then asks for plain text (see Directory).
Schedule::command('nova-poshta:load')->dailyAt('03:30')->withoutOverlapping();
