<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Seo\Baseline\Snapshot;
use Illuminate\Support\Facades\DB;

/**
 * P-310: every product address of the production snapshot is the slug of a published product of
 * ours, and every published product of ours is in the snapshot - compared byte for byte, in PHP.
 * The slug column is `utf8mb4_uca1400_ai_ci`, blind to case and diacritics, so SQL equality would
 * call `Kotelok` and `kotelok` the same and hide exactly the drift this guards.
 *
 * Run against whatever database is connected: the test seeds fixtures, `rental:catalogue:slugs:verify`
 * runs it on the real one. It does not read the legacy database.
 */
final class SnapshotSlugGuard
{
    /**
     * @return array{snapshot: list<string>, app: list<string>, missing: list<string>, extra: list<string>}
     *                                                                                                      missing: in the snapshot, not in our published products; extra: ours, not in the snapshot
     */
    public function compare(Snapshot $snapshot): array
    {
        $fromSnapshot = [];
        foreach ($snapshot->pages as $page) {
            if (preg_match('~^https://[^/]+/(?:ru/|ua/)?product/([^/]+)/$~', $page->url, $m)) {
                $fromSnapshot[rawurldecode($m[1])] = true;
            }
        }
        $fromSnapshot = array_map('strval', array_keys($fromSnapshot));

        $ours = array_map('strval', DB::table('catalogue_products')->where('is_published', true)->pluck('slug')->all());
        $ours = array_values(array_unique($ours));

        // array_diff compares as strings, byte for byte.
        $missing = array_values(array_diff($fromSnapshot, $ours));
        $extra = array_values(array_diff($ours, $fromSnapshot));
        sort($missing, SORT_STRING);
        sort($extra, SORT_STRING);

        return ['snapshot' => $fromSnapshot, 'app' => $ours, 'missing' => $missing, 'extra' => $extra];
    }

    public function report(Snapshot $snapshot): ReconciliationReport
    {
        $result = $this->compare($snapshot);
        $report = new ReconciliationReport;

        $report->check('адреси товарів: знімок і опубліковані товари', count($result['snapshot']), count($result['app']));
        foreach ($result['missing'] as $slug) {
            $report->fail('у знімку є, у нас немає: '.$slug);
        }
        foreach ($result['extra'] as $slug) {
            $report->fail('у нас є, у знімку немає: '.$slug);
        }

        return $report;
    }
}
