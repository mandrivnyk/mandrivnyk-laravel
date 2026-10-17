<?php

namespace Tests\Concerns;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;

/**
 * P-304: rows the storefront frame reads (slug, published flag, one name per language) and the
 * absolute address of the storefront host.
 */
trait CreatesStorefrontRecords
{
    /**
     * `$this->get()` runs every address through `trim(url($uri), '/')` (MakesHttpRequests::
     * prepareUrlForRequest), which strips a trailing slash before the request is even built - so a
     * test of an address that ENDS with a slash would silently send the one without. An absolute
     * address is handed over untouched.
     */
    protected function prepareUrlForRequest($uri)
    {
        return preg_match('~^https?://~', (string) $uri) === 1 ? $uri : parent::prepareUrlForRequest($uri);
    }

    protected function at(string $path): string
    {
        return 'http://'.config('sites.prokat.host').$path;
    }

    protected function category(string $slug, bool $active = true, ?string $uk = null, ?string $ru = null): CatalogueCategory
    {
        $category = CatalogueCategory::create(['slug' => $slug, 'is_active' => $active]);
        $category->translations()->create(['locale' => 'uk', 'name' => $uk ?? "Категорія {$slug}"]);
        $category->translations()->create(['locale' => 'ru', 'name' => $ru ?? "Категория {$slug}"]);

        return $category;
    }

    protected function product(string $slug, bool $published = true, ?string $uk = null, ?string $ru = null): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => $published]);
        $product->translations()->create(['locale' => 'uk', 'name' => $uk ?? "Товар {$slug}"]);
        $product->translations()->create(['locale' => 'ru', 'name' => $ru ?? "Товар ru {$slug}"]);

        return $product;
    }
}
