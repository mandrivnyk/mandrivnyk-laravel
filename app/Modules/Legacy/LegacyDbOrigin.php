<?php

namespace App\Modules\Legacy;

/**
 * P-410 (asked by P-386). Where the copy of the legacy database came from. The writer is
 * tools/legacy-db-load.sh: one JSON line per load in storage/app/legacy-db-origin.jsonl. This class only reads.
 *
 * Without a line the origin is UNKNOWN, and is said so in words, with the one bound the data itself gives. The
 * copy now on the volume was loaded before anything was recorded: the volume was created 2026-09-20, the dumps
 * we hold are of 20.09, yet the data holds a row of 2026-10-17 18:11 UTC (wa_app_settings
 * installer.update_counter_timestamp, found by P-386) - so some load step left no trace. Nothing is dated
 * backwards from that: the bound is the floor, not a date of loading.
 *
 * A line carries only the file's name, size, sha256, its own mtime and the time of loading - nothing of the data.
 */
class LegacyDbOrigin
{
    public const UNKNOWN_FLOOR = '2026-10-17 18:11 UTC';

    public static function path(): string
    {
        return env('LEGACY_DB_ORIGIN_FILE') ?: storage_path('app/legacy-db-origin.jsonl');
    }

    /** @return array<string, array<string, mixed>> the latest load per database */
    public static function loads(?string $path = null): array
    {
        $path ??= self::path();
        if (! is_file($path)) {
            return [];
        }

        $latest = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && isset($row['database'], $row['loaded_at'], $row['file'], $row['size'], $row['sha256'])) {
                $latest[$row['database']] = $row;
            }
        }

        return $latest;
    }

    /**
     * The lines for a report: one per recorded database, or the single honest "unknown" line.
     *
     * @return list<string>
     */
    public static function lines(?string $path = null): array
    {
        $loads = self::loads($path);
        if ($loads === []) {
            return [self::unknownLine()];
        }

        $out = [];
        foreach ($loads as $db => $r) {
            $out[] = sprintf(
                'Копія бази легасі %s — з файлу %s (%s Б, sha256 %s…), завантажена %s UTC',
                $db,
                $r['file'],
                number_format((int) $r['size'], 0, '', ' '),
                substr((string) $r['sha256'], 0, 12),
                str_replace('T', ' ', rtrim(substr((string) $r['loaded_at'], 0, 19), 'Z')),
            );
        }

        return $out;
    }

    public static function unknownLine(): string
    {
        return 'Копія бази легасі — походження невідоме: завантажена до того, як ми почали це записувати; '
            .'не старіша за '.self::UNKNOWN_FLOOR.' за рядком у даних (P-386, P-410)';
    }
}
