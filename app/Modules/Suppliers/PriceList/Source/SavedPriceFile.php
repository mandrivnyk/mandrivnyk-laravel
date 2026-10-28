<?php

namespace App\Modules\Suppliers\PriceList\Source;

use App\Modules\Suppliers\Models\StockSyncSupplier;
use Illuminate\Support\Facades\Storage;

/**
 * P-487, point 3 of the card: the run's file is KEPT, so a report can be re-read without downloading
 * the price list a second time. Carried over from `shopStocksyncPriceFile`: one file per supplier plus
 * a `.meta.json` beside it (the original name and the time), no schema change.
 *
 * It lives on the private `local` disk - `storage/app/private/suppliers/prices` - so nothing of a
 * supplier's price list is reachable over HTTP. The legacy named its files by an md5 of the profile id;
 * ours uses the id itself, because the hash hid nothing (the meta file stood beside it with the name).
 */
class SavedPriceFile
{
    private const DIRECTORY = 'suppliers/prices';

    private const DISK = 'local';

    public static function put(StockSyncSupplier|int $supplier, string $sourcePath, string $originalName): FetchedFile
    {
        $id = $supplier instanceof StockSyncSupplier ? (int) $supplier->id : $supplier;
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) ?: 'xlsx';

        self::forget($id);
        $relative = self::DIRECTORY.'/'.$id.'.'.$extension;
        $content = @file_get_contents($sourcePath);
        if ($content === false || ! Storage::disk(self::DISK)->put($relative, $content)) {
            throw new FetchFailure(FetchReason::CannotSave);
        }
        Storage::disk(self::DISK)->put(self::metaPath($id), (string) json_encode([
            'supplier_id' => $id,
            'orig_name' => basename($originalName),
            'ext' => $extension,
            'datetime' => now()->format('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE));

        return new FetchedFile(Storage::disk(self::DISK)->path($relative), basename($originalName));
    }

    public static function get(StockSyncSupplier|int $supplier): ?FetchedFile
    {
        $id = $supplier instanceof StockSyncSupplier ? (int) $supplier->id : $supplier;
        $meta = self::meta($id);
        if ($meta === null) {
            return null;
        }
        $relative = self::DIRECTORY.'/'.$id.'.'.($meta['ext'] ?? 'xlsx');
        if (! Storage::disk(self::DISK)->exists($relative)) {
            return null;
        }

        return new FetchedFile(Storage::disk(self::DISK)->path($relative), (string) ($meta['orig_name'] ?? ''));
    }

    /** @return array{supplier_id: int, orig_name: string, ext: string, datetime: string}|null */
    public static function meta(StockSyncSupplier|int $supplier): ?array
    {
        $id = $supplier instanceof StockSyncSupplier ? (int) $supplier->id : $supplier;
        $path = self::metaPath($id);
        if (! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }
        $meta = json_decode((string) Storage::disk(self::DISK)->get($path), true);

        return is_array($meta) ? $meta : null;
    }

    public static function forget(StockSyncSupplier|int $supplier): void
    {
        $id = $supplier instanceof StockSyncSupplier ? (int) $supplier->id : $supplier;
        foreach (Storage::disk(self::DISK)->files(self::DIRECTORY) as $file) {
            if (str_starts_with(basename($file), $id.'.') && ! str_ends_with($file, '.meta.json')) {
                Storage::disk(self::DISK)->delete($file);
            }
        }
        // P-534: the legacy's PriceFileDelete wipes the file AND its `.meta.json`; a meta left behind went on
        // saying "a file is saved" about a file that was not there.
        Storage::disk(self::DISK)->delete(self::metaPath($id));
    }

    private static function metaPath(int $id): string
    {
        return self::DIRECTORY.'/'.$id.'.meta.json';
    }
}
