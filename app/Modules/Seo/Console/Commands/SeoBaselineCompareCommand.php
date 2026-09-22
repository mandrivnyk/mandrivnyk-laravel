<?php

namespace App\Modules\Seo\Console\Commands;

use App\Modules\Seo\Baseline\Snapshot;
use App\Modules\Seo\Baseline\SnapshotComparator;
use Illuminate\Console\Command;

/**
 * Compares two `seo:baseline` snapshot files and prints the difference,
 * grouped by category. Exits non-zero if any blocking category from
 * docs/tasks/P-03-seo-baseline.md is not empty — see
 * SnapshotDiff::hasBlockingChanges() for the explicit per-category weight.
 */
class SeoBaselineCompareCommand extends Command
{
    protected $signature = 'seo:baseline:compare {before : Path to the earlier snapshot JSON file} {after : Path to the later snapshot JSON file}';

    protected $description = 'Compare two SEO baseline snapshots and report what changed';

    public function __construct(private readonly SnapshotComparator $comparator)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $beforePath = (string) $this->argument('before');
        $afterPath = (string) $this->argument('after');

        foreach (['before' => $beforePath, 'after' => $afterPath] as $label => $path) {
            if (! is_file($path)) {
                $this->components->error("Snapshot file not found ({$label}): {$path}");

                return self::FAILURE;
            }
        }

        try {
            $before = Snapshot::fromJson(file_get_contents($beforePath));
            $after = Snapshot::fromJson(file_get_contents($afterPath));
        } catch (\JsonException $exception) {
            $this->components->error('Could not parse a snapshot file: '.$exception->getMessage());

            return self::FAILURE;
        }

        $diff = $this->comparator->compare($before, $after);

        // Printed one line per writeln() call (not as a single block) so each line is its
        // own testable unit of console output.
        foreach (explode("\n", rtrim($diff->render(), "\n")) as $line) {
            $this->line($line);
        }

        return $diff->hasBlockingChanges() ? self::FAILURE : self::SUCCESS;
    }
}
