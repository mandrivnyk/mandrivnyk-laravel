<?php

namespace App\Modules\Orders\Console\Commands;

use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Orders\Etl\OrderPruner;
use Illuminate\Console\Command;

/**
 * P-333. Removes orders the legacy no longer gives, with their items, bookings and events, and only the
 * ones named on the command line. Dry run unless --apply. Requires the `legacy` compose profile up.
 * Prints ids and counts only.
 */
class OrdersPruneVanishedCommand extends Command
{
    protected $signature = 'orders:prune-vanished
        {legacy_ids* : shop_order.id of every order to remove, passed by hand}
        {--apply : Really remove; without it the plan is printed and nothing is written}';

    protected $description = 'Remove the named orders the legacy source no longer gives (P-333; owner\'s word, ids by hand)';

    public function __construct(private readonly OrderPruner $pruner)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $ids = array_map('intval', (array) $this->argument('legacy_ids'));
        $r = $this->pruner->run($ids, (bool) $this->option('apply'));

        $this->line(VanishedFromSource::line('Named', $r->requested));
        $r->notOurs === [] || $this->components->error(VanishedFromSource::line('not an order of ours', $r->notOurs));
        $r->stillInSource === [] || $this->components->error(VanishedFromSource::line('the source still gives them', $r->stillInSource));
        $r->notProkat === [] || $this->components->error(VanishedFromSource::line('not a prokat order', $r->notProkat));
        foreach ($r->held as $table => $n) {
            $this->components->error(sprintf('held by %s: %d row(s)', $table, $n));
        }

        $this->line('Before: '.$this->fmt($r->before).', total_amount '.$r->moneyBefore);

        if ($r->refused()) {
            $this->components->error('Refused: nothing was removed.');

            return self::FAILURE;
        }

        if (! $r->applied) {
            $this->components->info('Dry run: nothing was removed. Add --apply to remove exactly the rows above.');

            return self::SUCCESS;
        }

        $this->line('Removed: '.$this->fmt($r->removed));
        $this->line('After: '.$this->fmt($r->after));
        $this->components->info('Done.');

        return self::SUCCESS;
    }

    /** @param array<string, int> $counts */
    private function fmt(array $counts): string
    {
        return implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($counts), $counts));
    }
}
