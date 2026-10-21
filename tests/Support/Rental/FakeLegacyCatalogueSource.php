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

    /** @var array<string, array<int, string>> */
    private array $categoryUkTexts = ['description' => [], 'meta_title' => [], 'meta_description' => []];

    /** @var array<int, object> */
    private array $products = [];

    /** @var array<string, array<int, string>> */
    private array $productUkTexts = [
        'name' => [], 'prokat_name' => [], 'description' => [],
        'prokat_description' => [], 'summary' => [], 'prokat_extra_info' => [],
        'meta_title' => [], 'meta_description' => [],
    ];

    /** @var array<int, list<string>> */
    private array $productSkuCodes = [];

    /** @var array<int, list<object>> */
    private array $productUsedPriceSkus = [];

    /** @var list<object{product_id: int, category_id: int, sort: int}> */
    private array $categoryLinks = [];

    private int $storeProductTotal = 0;

    /** @var array<int, object> */
    private array $storeOnlyProducts = [];

    /**
     * `$url` defaults to `category-{$id}` (P-32,
     * docs/tasks/P-32-category-urls.md) when the test does not care about
     * the address specifically — distinct per legacy id, same as the real
     * `shop_category.url`'s measured global uniqueness.
     */
    public function addCategory(int $id, int $parentId, string $name, bool $status, ?string $ukName = null, ?string $url = null, ?int $leftKey = null, ?int $sortPriceTable = null): static
    {
        $this->categories[] = (object) [
            'id' => $id,
            'parent_id' => $parentId,
            'name' => $name,
            'status' => $status ? 1 : 0,
            'url' => $url ?? "category-{$id}",
            'description' => null,
            'meta_title' => null,
            'meta_description' => null,
            'left_key' => $leftKey,
            'sort_price_table' => $sortPriceTable,
        ];
        if ($ukName !== null) {
            $this->categoryUkNames[$id] = $ukName;
        }

        return $this;
    }

    /** P-112: ru texts of an already added category (the base columns). */
    public function setCategoryTexts(int $id, ?string $description = null, ?string $metaTitle = null, ?string $metaDescription = null): static
    {
        foreach ($this->categories as $row) {
            if ($row->id === $id) {
                $row->description = $description;
                $row->meta_title = $metaTitle;
                $row->meta_description = $metaDescription;
            }
        }

        return $this;
    }

    /** P-112: a uk_UA `mylang` text; subtype is description, meta_title or meta_description. */
    public function addCategoryUkText(string $subtype, int $categoryId, string $text): static
    {
        $this->categoryUkTexts[$subtype][$categoryId] = $text;

        return $this;
    }

    /**
     * A uk_UA name for a category id never passed to `addCategory()` — the
     * fixture equivalent of `categoryUkNames()`'s real shape (E-03: it
     * covers all 118 legacy categories, not just the 75 `categories()`
     * returns). Lets a test prove a store category's uk name is excluded
     * from the reconciler's expectation rather than trusted as-is.
     */
    public function addOutOfScopeCategoryUkName(int $categoryId, string $name): static
    {
        $this->categoryUkNames[$categoryId] = $name;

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
        ?string $videoUrl = null,
        // P-34, docs/tasks/P-34-main-variant.md: `shop_product.sku_id` and
        // whether that `shop_product_skus` row actually exists — a test
        // that wants to simulate one of the 4 dangling references passes
        // $mainSkuExists: false alongside a $mainSkuId that no `addVariant()`
        // call gives a matching legacy_id.
        ?int $mainSkuId = null,
        bool $mainSkuExists = true,
        // P-96: `shop_product.meta_title` / `meta_description`.
        ?string $metaTitle = null,
        ?string $metaDescription = null,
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
            // P-33, docs/tasks/P-33-product-video.md: `shop_product.video_url`.
            'video_url' => $videoUrl,
            'meta_title' => $metaTitle,
            'meta_description' => $metaDescription,
            // P-34, docs/tasks/P-34-main-variant.md: `shop_product.sku_id`
            // and whether that `shop_product_skus` row exists.
            'sku_id' => $mainSkuId,
            'main_sku_exists' => $mainSkuId !== null ? $mainSkuExists : false,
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

    /**
     * A `shop_category_products` row — E-03,
     * docs/tasks/E-03-rental-catalogue-scope.md. Deliberately independent of
     * `addCategory()`: a link can legally point at a category id
     * `categories()` never returns (a store branch), and the importer/
     * reconciler must drop exactly those, not be handed a pre-filtered set.
     */
    public function addCategoryLink(int $productId, int $categoryId, int $sort = 0): static
    {
        $this->categoryLinks[] = (object) ['product_id' => $productId, 'category_id' => $categoryId, 'sort' => $sort];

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

    public function categoryUkTexts(): array
    {
        return $this->categoryUkTexts;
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

    public function productCategoryLinks(): Collection
    {
        return collect($this->categoryLinks);
    }
}
