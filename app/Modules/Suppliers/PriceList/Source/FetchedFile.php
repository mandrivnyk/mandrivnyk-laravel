<?php

namespace App\Modules\Suppliers\PriceList\Source;

/**
 * P-487: the file a source handed over. `temporary` says whether it is ours to delete - a folder's
 * file belongs to the supplier and is never removed, a downloaded one lives in the run's own place.
 */
class FetchedFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $name,
        public readonly bool $temporary = false,
    ) {}

    public function size(): int
    {
        return is_file($this->path) ? (int) filesize($this->path) : 0;
    }

    public function cleanup(): void
    {
        if ($this->temporary && is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
