<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Models\CatalogueProduct;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * P-78: the "Ціна" column of the two catalogue product lists (the Товари
 * resource and the Каталог page) — defined here once, so a later change cannot
 * land in one list and miss the other.
 *
 * Three rules live here and nowhere else:
 *  - whole hryvnias with "грн", never a currency code, a thousands comma or
 *    kopecks (CLAUDE.md, owner 2026-10-02; same format as the variants block,
 *    cead2f9). Display only — the stored decimal keeps its kopecks;
 *  - the empty text is wider than any price, so it wraps and is set smaller
 *    (class `fi-rental-catalogue-price__empty`, catalogue-variants.css). The
 *    text itself is never shortened: it tells "no variants" from "the б/в
 *    variant has no price" (P-15);
 *  - P-37 / ADR 0023: sorting repeats the storefront price rule in one
 *    subquery, not MIN().
 */
final class ProductPriceColumn
{
    public const EMPTY_TEXT = '— немає варіантів або в б/в-варіанта немає ціни —';

    public const EMPTY_CLASS = 'fi-rental-catalogue-price__empty';

    public static function make(): TextColumn
    {
        return TextColumn::make('price')
            ->label(fn () => __('Ціна'))
            ->toggleable()
            ->formatStateUsing(fn (mixed $state): string => self::format($state))
            ->placeholder(self::emptyPlaceholder())
            ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                CatalogueProduct::priceSortSubquery(),
                $direction,
            ));
    }

    /** Same shape as VariantsBlockPresenter: `number_format(…, 0, ',', ' ')` + " грн". */
    public static function format(mixed $price): string
    {
        return number_format((float) $price, 0, ',', ' ').' '.__('грн');
    }

    public static function emptyPlaceholder(): HtmlString
    {
        return new HtmlString('<span class="'.self::EMPTY_CLASS.'">'.e(__(self::EMPTY_TEXT)).'</span>');
    }
}
