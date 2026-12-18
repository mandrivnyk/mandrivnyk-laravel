<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * P-192: the "Готовність" column of the catalogue product lists. A product made
 * by hand has no variants, and after P-15 its price, article and deposit base
 * all come from variants, so it cannot be rented out by the rules. An empty
 * price cell does not say that (it reads as "free" or as an oversight); this
 * column says it in words.
 *
 * Two lacks, kept apart on purpose, because they are cured in different places
 * (variant block vs the tariff section) and are counted separately:
 *  - no variant: nothing to take the price, the article or the deposit from;
 *  - no tariff: no `rental_tariffs` row, so the rental price per day is unknown.
 * A product with neither lack shows nothing: only what is missing is flagged.
 *
 * P-225: two more lacks, no Ukrainian and no Russian name (ADR 0009 asks for both).
 * A missing translation row and an empty or blank `name` are the same lack: either
 * way the storefront prints an empty title. Counted for every product, published or
 * not: the empty name belongs to the product, not to its publication.
 * Warning, like the tariff: a product without a name still sells, badly.
 *
 * Plain Filament badges, no own CSS (no Tailwind utilities in the admin, ADR 0019).
 * Both lists must eager-load `variants`, `tariff` and `translations`, else this costs a query per row.
 */
final class ProductReadinessColumn
{
    public const NO_VARIANT = 'Немає варіанта';

    public const NO_TARIFF = 'Немає тарифу';

    public const NO_NAME_UK = 'Немає української назви';

    public const NO_NAME_RU = 'Немає російської назви';

    /** ADR 0009: both languages are required. Locale => lack. */
    private const NAME_LACKS = ['uk' => self::NO_NAME_UK, 'ru' => self::NO_NAME_RU];

    /** @return list<string> */
    public static function lacks(CatalogueProduct $product): array
    {
        $lacks = [];
        if ($product->variants->isEmpty()) {
            $lacks[] = self::NO_VARIANT;
        }
        if ($product->tariff === null) {
            $lacks[] = self::NO_TARIFF;
        }
        foreach (self::NAME_LACKS as $locale => $lack) {
            $name = $product->translations->firstWhere('locale', $locale)?->name;
            if ($name === null || trim($name) === '') {
                $lacks[] = $lack;
            }
        }

        return $lacks;
    }

    public static function make(): TextColumn
    {
        return TextColumn::make('readiness')
            ->label(fn () => __('Готовність'))
            ->state(fn (CatalogueProduct $record): array => self::lacks($record))
            ->formatStateUsing(fn (string $state): string => __($state))
            ->badge()
            ->color(fn (string $state): string => $state === self::NO_VARIANT ? 'danger' : 'warning')
            ->placeholder('—')
            ->toggleable();
    }

    public static function filter(): SelectFilter
    {
        return SelectFilter::make('readiness')
            ->label(fn () => __('Незавершені'))
            ->options([
                'no_variant' => __('Без варіанта'),
                'no_tariff' => __('Без тарифу'),
                'no_name_uk' => __('Без української назви'),
                'no_name_ru' => __('Без російської назви'),
            ])
            ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                'no_variant' => $query->whereDoesntHave('variants'),
                'no_tariff' => $query->whereDoesntHave('tariff'),
                'no_name_uk' => self::withoutName($query, 'uk'),
                'no_name_ru' => self::withoutName($query, 'ru'),
                default => $query,
            });
    }

    private static function withoutName(Builder $query, string $locale): Builder
    {
        return $query->whereDoesntHave('translations', fn (Builder $t) => $t
            ->where('locale', $locale)
            ->whereNotNull('name')
            ->whereRaw("TRIM(name) <> ''"));
    }
}
