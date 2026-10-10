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
 * Plain Filament badges, no own CSS (no Tailwind utilities in the admin, ADR 0019).
 * Both lists must eager-load `variants` and `tariff`, else this costs a query per row.
 */
final class ProductReadinessColumn
{
    public const NO_VARIANT = 'Немає варіанта';

    public const NO_TARIFF = 'Немає тарифу';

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

        return $lacks;
    }

    public static function make(): TextColumn
    {
        return TextColumn::make('readiness')
            ->label('Готовність')
            ->state(fn (CatalogueProduct $record): array => self::lacks($record))
            ->badge()
            ->color(fn (string $state): string => $state === self::NO_VARIANT ? 'danger' : 'warning')
            ->placeholder('—')
            ->toggleable();
    }

    public static function filter(): SelectFilter
    {
        return SelectFilter::make('readiness')
            ->label('Незавершені')
            ->options([
                'no_variant' => 'Без варіанта',
                'no_tariff' => 'Без тарифу',
            ])
            ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                'no_variant' => $query->whereDoesntHave('variants'),
                'no_tariff' => $query->whereDoesntHave('tariff'),
                default => $query,
            });
    }
}
