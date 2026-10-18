<?php

namespace App\Modules\Delivery\Console\Commands;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Delivery\NovaPoshta\LoadFailed;
use App\Modules\Delivery\NovaPoshta\Loader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * P-343. Loads the cities and branches of Nova Poshta into our tables - the one thing in the application that
 * asks the carrier's server, and never while a page is answered. Run daily by the scheduler (routes/console.php);
 * by hand when needed. `--status` asks nothing of anyone: it prints how old the directory is and exits with
 * failure when it is not fresh, which is how a stale directory is noticed.
 *
 * It prints counts and dates only. The key is never printed; a failed load is logged as a fixed reason code.
 */
class NovaPoshtaLoadCommand extends Command
{
    protected $signature = 'nova-poshta:load {--status : Only print the state of the directory; ask no one}';

    protected $description = 'Load the cities and branches of Nova Poshta for the checkout (P-343), or print how fresh they are';

    /**
     * P-354: asked by the schedule (routes/console.php) to decide whether the night run starts at all. No key is a state of
     * the setup, not a failure: the run is skipped and writes nothing. By hand, `handle()` still says it and fails.
     */
    public static function keyIsSet(): bool
    {
        return app(Loader::class)->hasKey();
    }

    public function handle(Directory $directory, Loader $loader): int
    {
        if ($this->option('status')) {
            return $this->status($directory);
        }

        try {
            $r = $loader->load();
        } catch (LoadFailed $e) {
            Log::warning('The directory of Nova Poshta was not loaded', ['reason' => $e->reason]);
            $this->components->error($e->getMessage());
            $this->line('The directory was left as it was.');
            $this->status($directory);

            return self::FAILURE;
        }

        $this->line(sprintf('Loaded %d cities and %d branches (rows without a city name or a key: %d).', $r['cities'], $r['branches'], $r['skipped']));
        $this->line(sprintf('Gone from the carrier\'s list and removed: %d cities, %d branches.', $r['removed_cities'], $r['removed_branches']));
        $this->secondNames($directory);
        $this->components->info('Done.');

        return self::SUCCESS;
    }

    /** P-353: how many rows the Russian page shows in Ukrainian for want of a Russian name - said as a number, not left silent. */
    private function secondNames(Directory $directory): void
    {
        $n = $directory->withoutSecondName();
        $this->line(sprintf(
            'Without a Russian name (shown in Ukrainian on /ru/): %d of %d cities, %d of %d branches.',
            $n['cities'], $n['cities_total'], $n['branches'], $n['branches_total'],
        ));
    }

    private function status(Directory $directory): int
    {
        $state = $directory->state();
        $load = $directory->lastLoad();
        $this->line(sprintf(
            'State: %s. Last load: %s. In the directory: %d cities, %d branches. Offered to the checkout for %d days after a load.',
            $state, $load?->finished_at?->toDateTimeString() ?? 'never', NovaPoshtaCity::query()->count(), NovaPoshtaBranch::query()->count(), $directory->freshDays(),
        ));
        $this->secondNames($directory);
        if ($state !== 'fresh') {
            $this->components->warn('The checkout asks for the city and the branch as plain text.');
        }

        return $state === 'fresh' ? self::SUCCESS : self::FAILURE;
    }
}
