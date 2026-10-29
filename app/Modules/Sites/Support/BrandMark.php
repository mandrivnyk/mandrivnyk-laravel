<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Models\CurrentShopSetting;
use Illuminate\Support\Facades\Storage;

/**
 * P-548: the mark in the header. The path comes from the shop settings: a leading slash is a file shipped in `public/`
 * (the live site's mark), anything else is a file the owner uploaded to the `public` disk. Nothing set, or the file is
 * gone, or it is not an image: null, and the header shows our vector.
 */
final class BrandMark
{
    /** @return array{src: string, width: int, height: int}|null */
    public static function current(): ?array
    {
        $path = app(CurrentShopSetting::class)->brandMark();
        if ($path === null) {
            return null;
        }

        if (str_starts_with($path, '/')) {
            $file = public_path(ltrim($path, '/'));
            $src = $path;
        } else {
            $disk = Storage::disk('public');
            if (str_contains($path, '..') || ! $disk->exists($path)) {
                return null;
            }
            $file = $disk->path($path);
            $src = $disk->url($path);
        }

        $size = is_file($file) ? @getimagesize($file) : false;
        if ($size === false || (int) $size[0] < 1 || (int) $size[1] < 1) {
            return null;
        }

        return ['src' => $src.'?v='.filemtime($file), 'width' => (int) $size[0], 'height' => (int) $size[1]];
    }
}
