<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyVariantSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the real `legacy_prokat` connection, for E-06
 * (docs/tasks/E-06-product-variants-etl.md) — CLAUDE.md: "Тести не ходять
 * у легасі-базу: перетворення перевіряються на фікстурах."
 */
class FakeLegacyVariantSource implements LegacyVariantSource
{
    /** @var list<object> */
    private array $variants = [];

    /** @var array<int, string> */
    private array $variantUkNames = [];

    /** @var list<object> */
    private array $suppliers = [];

    /** @var list<object{sku_id:int, count:int}> */
    private array $shopStockRows = [];

    /** @var list<object{sku_id:int, count:int}> */
    private array $warehouseStockRows = [];

    /** @var array<int, int> */
    private array $warehouseSupplierBySku = [];

    /** @var array<int, int> */
    private array $mainSkuIds = [];

    public function addVariant(
        int $id,
        int $productId,
        ?string $name,
        ?string $sku,
        ?string $barcode,
        float $price,
        bool $available = true,
        int $sort = 0,
        ?int $count = null,
    ): static {
        $this->variants[] = (object) [
            'id' => $id,
            'product_id' => $productId,
            'name' => $name,
            'sku' => $sku,
            'scanbarcode_barcode' => $barcode,
            'price' => $price,
            'available' => $available ? 1 : 0,
            'sort' => $sort,
            'count' => $count,
        ];

        return $this;
    }

    public function addVariantUkName(int $skuId, string $name): static
    {
        $this->variantUkNames[$skuId] = $name;

        return $this;
    }

    public function addSupplier(int $id, string $code, string $name, bool $enabled = true): static
    {
        $this->suppliers[] = (object) ['id' => $id, 'code' => $code, 'name' => $name, 'enabled' => $enabled ? 1 : 0];

        return $this;
    }

    public function addShopStockRow(int $skuId, int $count): static
    {
        $this->shopStockRows[] = (object) ['sku_id' => $skuId, 'count' => $count];

        return $this;
    }

    public function addWarehouseStockRow(int $skuId, int $count): static
    {
        $this->warehouseStockRows[] = (object) ['sku_id' => $skuId, 'count' => $count];

        return $this;
    }

    /**
     * @param  int  $supplierId  the *last* supplier a sku_id is assigned wins,
     *                            same as calling this twice for the same sku_id
     *                            with different suppliers in the real repository
     */
    public function addWarehouseSupplierForSku(int $skuId, int $supplierId): static
    {
        $this->warehouseSupplierBySku[$skuId] = $supplierId;

        return $this;
    }

    /**
     * P-34, docs/tasks/P-34-main-variant.md: `shop_product.sku_id`. Pass a
     * `$skuId` no `addVariant()` call uses as its `id` to simulate one of
     * the 4 dangling references.
     */
    public function addMainSkuId(int $productLegacyId, int $skuId): static
    {
        $this->mainSkuIds[$productLegacyId] = $skuId;

        return $this;
    }

    public function variants(): Collection
    {
        return collect($this->variants);
    }

    public function variantUkNames(): array
    {
        return $this->variantUkNames;
    }

    public function suppliers(): Collection
    {
        return collect($this->suppliers);
    }

    public function shopStockRows(): Collection
    {
        return collect($this->shopStockRows);
    }

    public function warehouseStockRows(): Collection
    {
        return collect($this->warehouseStockRows);
    }

    public function warehouseSupplierBySku(): array
    {
        return $this->warehouseSupplierBySku;
    }

    public function mainSkuIds(): array
    {
        return $this->mainSkuIds;
    }
}
