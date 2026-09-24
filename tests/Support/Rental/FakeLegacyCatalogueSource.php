<?php

namespace Tests\Support\Rental;

use App\Modules\Rental\Etl\LegacyCatalogueSource;
use Illuminate\Support\Collection;

/**
 * In-memory stand-in for the real `legacy_prokat` connection, built from
 * plain PHP fixtures instead of a database. CLAUDE.md: "Тести не ходять
 * у легасі-базу: перетворення перевіряються на фікстурах."
 */
class FakeLegacyCatalogueSource implements LegacyCatalogueSource
{
    /** @var array<int, object> */
    private array $categories = [];

    /** @var array<int, string> */
    private array $categoryUkNames = [];

    /** @var array<int, object> */
    private array $products = [];

    /** @var array<string, array<int, string>> */
    private array $productUkTexts = [
        'name' => [], 'prokat_name' => [], 'description' => [],
        'prokat_description' => [], 'summary' => [], 'prokat_extra_info' => [],
    ];

    /** @var array<int, list<string>> */
    private array $productSkuCodes = [];

    /** @var array<int, list<object>> */
    private array $productUsedPriceSkus = [];

    private int $storeProductTotal = 0;

    /** @var array<int, object> */
    private array $storeOnlyProducts = [];

    public function addCategory(int $id, int $parentId, string $name, bool $status, ?string $ukName = null): static
    {
        $this->categories[] = (object) ['id' => $id, 'parent_id' => $parentId, 'name' => $name, 'status' => $status ? 1 : 0];
        if ($ukName !== null) {
            $this->categoryUkNames[$id] = $ukName;
        }

        return $this;
    }

    /**
     * @param  array<int, int>  $prices  day => price for days 1..14 not listed default to 0
     */
    public function addProduct(
        int $productId,
        int $prokatId,
        ?int $categoryId,
        string $url,
        bool $enabled,
        ?string $prokatName,
        ?string $productName,
        ?string $prokatDescription,
        ?string $productDescription,
        ?string $productSummary,
        ?string $prokatExtraInfo,
        float $depositPrice,
        int $minimumRentalDaysOverride,
        int $weekendMode,
        int $maximumQuantity,
        int $bufferDays,
        array $prices,
        int $priceNext,
        int $productStatus = 1,
        float $productPrice = 0.0,
    ): static {
        $row = [
            'prokat_id' => $prokatId,
            'product_id' => $productId,
            'enabled' => $enabled ? 1 : 0,
            'prokat_name' => $prokatName,
            'prokat_description' => $prokatDescription,
            'prokat_extra_info' => $prokatExtraInfo,
            'deposit_price' => $depositPrice,
            'minimum_rental_days_override' => $minimumRentalDaysOverride,
            'weekend_mode' => $weekendMode,
            'maximum_quantity' => $maximumQuantity,
            'buffer_days' => $bufferDays,
            'price_next' => $priceNext,
            'category_id' => $categoryId,
            'url' => $url,
            'product_name' => $productName,
            'product_description' => $productDescription,
            'product_summary' => $productSummary,
            'product_status' => $productStatus,
            'product_price' => $productPrice,
        ];
        for ($day = 1; $day <= 14; $day++) {
            $row["price_{$day}"] = $prices[$day] ?? 0;
        }

        $this->products[] = (object) $row;

        return $this;
    }

    public function addProductUkText(string $subtype, int $productId, string $text): static
    {
        $this->productUkTexts[$subtype][$productId] = $text;

        return $this;
    }

    public function addSku(int $productId, string $code): static
    {
        $this->productSkuCodes[$productId][] = $code;

        return $this;
    }

    /**
     * SKU row for the "used" (б/у) price rule — E-02:
     * docs/tasks/E-02-rental-prices-etl.md. Independent of `addSku()`: the
     * article rule and the used-price rule read different SKU fields, and
     * the real repository queries them with the same shape but not the
     * same intent.
     */
    public function addUsedPriceSku(int $productId, ?string $name, ?string $sku, float $price, bool $available = true): static
    {
        $this->productUsedPriceSkus[$productId][] = (object) [
            'product_id' => $productId,
            'name' => $name,
            'sku' => $sku,
            'price' => $price,
            'available' => $available ? 1 : 0,
        ];

        return $this;
    }

    public function setStoreProductTotal(int $total): static
    {
        $this->storeProductTotal = $total;

        return $this;
    }

    public function addStoreOnlyProduct(int $id, int $status): static
    {
        $this->storeOnlyProducts[] = (object) ['id' => $id, 'status' => $status];

        return $this;
    }

    public function categories(): Collection
    {
        return collect($this->categories);
    }

    public function categoryUkNames(): array
    {
        return $this->categoryUkNames;
    }

    public function products(): Collection
    {
        return collect($this->products);
    }

    public function productUkTexts(): array
    {
        return $this->productUkTexts;
    }

    public function productSkuCodes(): array
    {
        return $this->productSkuCodes;
    }

    public function productUsedPriceSkus(): array
    {
        return $this->productUsedPriceSkus;
    }

    public function storeProductTotal(): int
    {
        return $this->storeProductTotal;
    }

    public function storeOnlyProducts(): Collection
    {
        return collect($this->storeOnlyProducts);
    }
}
