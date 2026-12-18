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
// P-369: "at night" is counted on the clock of the shop, not of the application (UTC, which is how the database stores
// time): 03:30 is 03:30 in Kyiv before and after the clocks change, and only the UTC moment moves. The zone is not named
// here - it is set on the WHOLE schedule in AppServiceProvider from config/shop.php, so a task added below gets it too.
Schedule::command('nova-poshta:load')->dailyAt('03:30')->withoutOverlapping()
    ->skip(fn (): bool => ! NovaPoshtaLoadCommand::keyIsSet());

// P-685: the daily numbers stood still from 01.11 because the instrument of P-510 existed and nobody ran it. The
// graph on «Розробка» then looked FRESH while it was frozen, which is worse than an empty graph. Now the skeleton
// is written by the schedule, and the human part («Що сталося») stays an optional note a person adds.
//
// `--backfill` and not a bare run on purpose: without it `docs:day` only PRINTS, and `--backfill` writes a file
// for every day that has commits and none yet - so a day the machine was off is picked up on the next run instead
// of being lost. It never rewrites a report that exists, so a human's words are never overwritten. `--index`
// rewrites docs/daily/README.md after them.
//
// 03:50, after the directory of Nova Poshta at 03:30: both are night work on the shop's clock (the zone is set on
// the whole schedule, see above), and they do not have to share the minute.
//
// What this costs, named here because it bit before (P-529): the files land in the TRACKED tree, so they appear as
// untracked until a publication commits them - and a file written in the middle of `tools/verify.sh` makes its
// `tree` row red on a tree that moved. That is a loud, explained failure, not a silent one, and the alternative -
// a graph that lies about being fresh - is the thing this card was opened to end.
Schedule::command('docs:day --backfill --index')->dailyAt('03:50')->withoutOverlapping();
