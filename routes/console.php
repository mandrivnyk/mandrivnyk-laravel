<?php

use App\Modules\Delivery\Console\Commands\NovaPoshtaLoadCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// P-343: the directory of Nova Poshta for the checkout, loaded at night - never while a page is answered.
// P-354: without the key the night run does not start and writes nothing - a missing key is a state of the setup, not a
// failure, and a daily line about it teaches nobody to read the log. By hand the command still says so and fails.
// With the key a failed load is still logged (the command's own Log::warning). The state is shown on the admin screen.
Schedule::command('nova-poshta:load')->dailyAt('03:30')->withoutOverlapping()
    ->skip(fn (): bool => ! NovaPoshtaLoadCommand::keyIsSet());
