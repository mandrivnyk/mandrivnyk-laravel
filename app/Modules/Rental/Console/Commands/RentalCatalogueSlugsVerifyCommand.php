<?php

namespace App\Modules\Rental\Console\Commands;

use App\Modules\Rental\Etl\SnapshotSlugGuard;
use App\Modules\Seo\Baseline\Snapshot;
use Illuminate\Console\Command;

/**
 * P-310: product slugs against the production snapshot. Needs no legacy database. Not part of
 * `verify-all` on purpose: that one reconciles against the legacy dump, this one against the
 * snapshot, and the fixtures of its tests are not the snapshot.
 */
class RentalCatalogueSlugsVerifyCommand extends Command
{
    protected $signature = 'rental:catalogue:slugs:verify {--snapshot=docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json}';

    protected $description = 'Compare the slugs of published products with the product addresses of the production snapshot';

    public function handle(SnapshotSlugGuard $guard): int
    {
        $path = base_path((string) $this->option('snapshot'));
        $report = $guard->report(Snapshot::fromJson((string) file_get_contents($path)));

        foreach ($report->lines as $line) {
            $this->line($line);
        }

        if ($report->ok) {
            $this->components->info('Slugs match the snapshot.');

            return self::SUCCESS;
        }

        $this->components->error('Slugs differ from the snapshot - see MISMATCH lines above.');

        return self::FAILURE;
    }
}
