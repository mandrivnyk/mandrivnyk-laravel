<?php

namespace App\Modules\Legacy\Console\Commands;

use App\Modules\Legacy\LegacyDbOrigin;
use Illuminate\Console\Command;

/**
 * P-410. Prints where the copy of the legacy database came from, one line per database, ready to be pasted into a
 * report of any card that measures "from the legacy database". Reads one local file; touches no database.
 */
class LegacyDbOriginCommand extends Command
{
    protected $signature = 'legacy:db:origin';

    protected $description = 'Say where and when the legacy database copy was loaded (P-410), or that this is unknown';

    public function handle(): int
    {
        foreach (LegacyDbOrigin::lines() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
