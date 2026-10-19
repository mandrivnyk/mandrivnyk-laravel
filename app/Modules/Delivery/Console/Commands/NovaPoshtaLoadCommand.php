<?php

namespace App\Modules\Delivery\Console\Commands;

use App\Modules\Delivery\Models\NovaPoshtaBranch;
use App\Modules\Delivery\Models\NovaPoshtaCity;
use App\Modules\Delivery\NovaPoshta\Directory;
use App\Modules\Delivery\NovaPoshta\LoadFailed;
use App\Modules\Delivery\NovaPoshta\Loader;
use App\Modules\Rental\ShopTime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * P-366: the load walks the country in pages of `getWarehouses` (see {@see Loader}); the cities come from the branch rows.
 *
 * P-343. Loads the cities and branches of Nova Poshta into our tables - the one thing in the application that
 * asks the carrier's server, and never while a page is answered. Run daily by the scheduler (routes/console.php);
 * by hand when needed. `--status` asks nothing of anyone: it prints how old the directory is and exits with
 * failure when it is not fresh, which is how a stale directory is noticed.
 *
 * It prints counts and dates only. The key is never printed; a failed load is logged as a fixed reason code.
 */
class NovaPoshtaLoadCommand extends Command
{
    protected $signature = 'nova-poshta:load {--status : Only print the state of the directory; ask no one}
        {--dry-run : Ask the first page only, write nothing, and say how many pages a full load means}';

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

        if ($this->option('dry-run')) {
            return $this->dryRun($loader);
        }

        try {
            $r = $loader->load();
        } catch (LoadFailed $e) {
            Log::warning('The directory of Nova Poshta was not loaded', ['reason' => $e->reason]);
            $this->components->error($e->getMessage());
            if ($e->progress !== []) {
                $this->line(sprintf(
                    'Failed at getWarehouses, page %d: %d cities with a branch and %d branches had been read; none of it was kept.',
                    $e->progress['page'] ?? 0, $e->progress['cities'] ?? 0, $e->progress['branches'] ?? 0,
                ));
            }
            $this->line('The directory was left as it was.');
            $this->status($directory);

            return self::FAILURE;
        }

        $this->line(sprintf('Loaded %d cities and %d branches (skipped: %d).', $r['cities'], $r['branches'], $r['skipped']));
        $this->line(sprintf(
            'Walked %d pages, %d rows; left out as legacy does: %d postomats, %d branches not Working.',
            $r['pages'], $r['rows'], $r['postomats'], $r['not_working'],
        ));
        foreach ($r['skipped_why'] as $why => $n) {
            $this->line(sprintf('  skipped, %s: %d', str_replace('_', ' ', $why), $n));
        }
        $this->line(sprintf('Gone from the carrier\'s list and removed: %d cities, %d branches.', $r['removed_cities'], $r['removed_branches']));
        $this->secondNames($directory);
        if ($r['failed_pages'] > 0) {
            $this->components->error(sprintf(
                '%d pages did not answer and were skipped; nothing was removed, earlier rows stay. Pages: %s.',
                $r['failed_pages'], Directory::pagesText($r['failed_page_numbers']),
            ));
            $this->line('  why: '.Directory::whyText($r['failed_page_why']).'.');
            $this->stale($directory);
            Log::warning('Pages of Nova Poshta were skipped in a load', ['count' => $r['failed_pages']]);

            return self::FAILURE;
        }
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
        $this->line(sprintf('Without a Russian address (shown in Ukrainian on /ru/): %d of %d branches.', $directory->withoutSecondAddress(), $n['branches_total']));
    }

    /** P-358: how many cities carry rows older than the last load, and since when. */
    private function stale(Directory $directory): void
    {
        $stale = $directory->staleCities();
        $this->line(sprintf('Stale cities (rows older than the last load): %d%s.', $stale['count'], $stale['since'] === null ? '' : ', the oldest since '.ShopTime::stamp($stale['since'])));
    }

    /** P-366: one call, the first page; nothing is written. A full load is that many pages, one call each. */
    private function dryRun(Loader $loader): int
    {
        try {
            $r = $loader->dryRun();
        } catch (LoadFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($r['pages'] === null) {
            $this->line(sprintf('Dry run: nothing was written. The first page gave %d rows and no total, so the number of pages is not known.', $r['rows_on_page']));

            return self::SUCCESS;
        }
        $this->line(sprintf('Dry run: nothing was written. The carrier lists %d branches (before postomats and closed ones are left out).', $r['total']));
        $this->line(sprintf('A full load would make %d calls: %d pages of %d rows, one getWarehouses each.', $r['pages'], $r['pages'], Loader::PAGE_SIZE));

        return self::SUCCESS;
    }

    private function status(Directory $directory): int
    {
        $state = $directory->state();
        $load = $directory->lastLoad();
        $this->line(sprintf(
            'State: %s. Last load: %s. In the directory: %d cities, %d branches. Offered to the checkout for %d days after a load.',
            $state, ShopTime::stamp($load?->finished_at) ?? 'never', NovaPoshtaCity::query()->count(), NovaPoshtaBranch::query()->count(), $directory->freshDays(),
        ));
        $this->secondNames($directory);
        $this->stale($directory);
        $full = $directory->lastFullLoad();
        $this->line('Last complete load (every page answered): '.(ShopTime::stamp($full?->finished_at) ?? 'never').'.');
        if ($state === 'partial') {
            $missed = $directory->missedPages();
            $this->components->warn(sprintf(
                'Partial: the last load got no answer to %d pages (%s), so what stands only on them is not refreshed, and a closed branch is not removed until a complete load.',
                $missed['pages'], Directory::pagesText($missed['numbers']),
            ));
            $this->line('  why: '.Directory::whyText($missed['why']).'.');
        } elseif ($state !== 'fresh') {
            $this->components->warn('The checkout asks for the city and the branch as plain text.');
        }

        // P-367: only a fresh AND complete directory is success; partial fails like stale and none.
        return $state === 'fresh' ? self::SUCCESS : self::FAILURE;
    }
}
