<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyImageSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the real `legacy_prokat` connection, for E-07
 * (docs/tasks/E-07-product-images-etl.md) — CLAUDE.md: "Тести не ходять у
 * легасі-базу: перетворення перевіряються на фікстурах."
 */
class FakeLegacyImageSource implements LegacyImageSource
{
    /** @var list<object> */
    private array $images = [];

    /** @var list<object{sku_id:int, image_id:int}> */
    private array $links = [];

    public function addImage(
        int $id,
        int $productId,
        int $sort,
        int $width,
        int $height,
        ?int $size,
        string $filename,
        ?string $originalFilename,
        ?string $ext,
    ): static {
        $this->images[] = (object) [
            'id' => $id,
            'product_id' => $productId,
            'sort' => $sort,
            'width' => $width,
            'height' => $height,
            'size' => $size,
            'filename' => $filename,
            'original_filename' => $originalFilename,
            'ext' => $ext,
        ];

        return $this;
    }

    public function addVariantImageLink(int $skuId, int $imageId): static
    {
        $this->links[] = (object) ['sku_id' => $skuId, 'image_id' => $imageId];

        return $this;
    }

    public function images(): Collection
    {
        return collect($this->images);
    }

    public function variantImageLinks(): Collection
    {
        return collect($this->links);
    }
}
