<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyCategoryImageSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for `shop_wmimageincat_images` (P-51). Rows added with
 * `addRow()` are in scope; `addOutOfScopeRows()` only raises the table total,
 * like the 20 rows of categories that are not carried over.
 */
class FakeLegacyCategoryImageSource implements LegacyCategoryImageSource
{
    /** @var list<object> */
    private array $rows = [];

    private int $outOfScope = 0;

    public function addRow(int $id, int $categoryId, string $fileName, string $ext = 'jpg', int $width = 568, int $height = 538, int $size = 1): static
    {
        $this->rows[] = (object) [
            'id' => $id, 'category_id' => $categoryId, 'type_image' => 'image',
            'file_name' => $fileName, 'ext' => $ext, 'width' => $width, 'height' => $height, 'size' => $size,
        ];

        return $this;
    }

    public function addOutOfScopeRows(int $count): static
    {
        $this->outOfScope += $count;

        return $this;
    }

    public function rows(): Collection
    {
        return collect($this->rows);
    }

    public function totalRows(): int
    {
        return count($this->rows) + $this->outOfScope;
    }
}
