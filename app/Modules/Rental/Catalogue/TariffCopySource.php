<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use BackedEnum;
use Illuminate\Support\Collection;

/**
 * P-664 (docs/tasks/P-664-copy-tariff-from-product.md): джерела для дії «Скопіювати тариф з товару…» у
 * формі товару й значення, якими дія заповнює поля форми. Лише читає: у БД не пише, тариф джерела не чіпає.
 */
class TariffCopySource
{
    /**
     * Категорії, з яких дозволено брати тариф: материнська категорія даної та всі її прямі підкатегорії
     * (тобто сама категорія, її «сестри» й материнська). Якщо в даної немає материнської — вона сама й її діти.
     *
     * @return list<int>
     */
    public static function categoryIds(?int $categoryId): array
    {
        if ($categoryId === null) {
            return [];
        }

        $category = CatalogueCategory::find($categoryId);
        if ($category === null) {
            return [];
        }

        $rootId = $category->parent_id ?? $category->id;

        return CatalogueCategory::query()
            ->where('id', $rootId)
            ->orWhere('parent_id', $rootId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Товари з тарифом у дозволених категоріях, без самого поточного товару.
     *
     * @return Collection<int, CatalogueProduct>
     */
    public static function candidates(?int $categoryId, ?int $exceptProductId): Collection
    {
        $ids = self::categoryIds($categoryId);
        if ($ids === []) {
            return collect();
        }

        return CatalogueProduct::query()
            ->whereIn('catalogue_category_id', $ids)
            ->when($exceptProductId !== null, fn ($q) => $q->where('id', '!=', $exceptProductId))
            ->whereHas('tariff')
            ->with('translations')
            ->orderBy('id')
            ->get();
    }

    /** @return array<int, string> id товару => назва для списку вибору */
    public static function options(?int $categoryId, ?int $exceptProductId): array
    {
        return self::candidates($categoryId, $exceptProductId)
            ->mapWithKeys(fn (CatalogueProduct $p) => [$p->id => CatalogueJournal::productTitle($p).' ('.$p->slug.')'])
            ->all();
    }

    /**
     * Чи дозволено брати тариф з цього товару для даної категорії (захист від підміни значення в запиті).
     */
    public static function isAllowed(int $sourceId, ?int $categoryId, ?int $exceptProductId): bool
    {
        return self::candidates($categoryId, $exceptProductId)->contains('id', $sourceId);
    }

    /**
     * Значення полів форми з тарифу джерела: `tariff.*` і `tariff_tiers` (день => ціна).
     *
     * @return array{tariff: array<string, mixed>, tariff_tiers: array<int, mixed>}|null null, якщо тарифу нема
     */
    public static function formState(CatalogueProduct $source): ?array
    {
        /** @var RentalTariff|null $tariff */
        $tariff = $source->tariff()->with('tiers')->first();
        if ($tariff === null) {
            return null;
        }

        $weekend = $tariff->weekend_mode;

        return [
            'tariff' => [
                'currency' => $tariff->currency,
                'price_next' => $tariff->price_next,
                'tier_count' => $tariff->tier_count,
                'weekend_mode' => $weekend instanceof BackedEnum ? $weekend->value : $weekend,
            ],
            'tariff_tiers' => $tariff->tiers->pluck('price', 'day')->all(),
        ];
    }
}
