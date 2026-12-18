<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;

/**
 * P-547: which variants have no Ukrainian name, said where a person decides what a customer will see. P-579 added
 * the worse neighbour - the variants with no name in ANY language ({@see self::isNameless()}), which until then were
 * visible nowhere in the catalogue at all.
 *
 * Nothing is translated and nothing is written (E-06: no Ukrainian - no `locale='uk'` row). The storefront label
 * keeps falling back to the Russian row ({@see VariantsBlockPresenter::displayName()}); this only SHOWS the gap.
 * "Lacks" is the same test the storefront label makes: no uk row, or a uk name that is null or blank.
 * The count is always counted from the data, never written down.
 */
class VariantLanguageGap
{
    /**
     * P-556: the neighbouring case - not "no Ukrainian" but no label AT ALL. Such a variant is not offered on the unit
     * card and does not select itself (P-545), and a unit that points at one does not make the product read from the
     * park ({@see RentalChoiceSource::isNamed()}). Nothing is named for the person: the name comes from the catalogue.
     */
    public const UNNAMED_VARIANT = 'У цього варіанта немає назви: клієнт не зможе його вибрати, і одиниця з ним не робить перелік на вітрині парковим. Назвіть його на картці товару, у блоці варіантів.';

    /** P-556: beside the variant field, how many used rows the list leaves out because they have no label. */
    public static function unnamedSentence(int $count): string
    {
        return $count <= 0 ? '' : __('У списку немає б/в-рядків без назви (:count): їх неможливо прочитати. Назвіть їх на картці товару, у блоці варіантів, — тоді вони зʼявляться тут.', ['count' => $count]);
    }

    /**
     * P-579: the WORSE case - no label in any language at all, not merely «no Ukrainian». Such a variant is already
     * harmless on the storefront: it offers itself nowhere and makes no product read its list from the park
     * ({@see RentalChoiceSource::isNamed()}, proved by P-556). That is exactly why it is dangerous: it is an INVISIBLE
     * hole, and nobody names what nobody can see.
     *
     * Not to be confused with {@see self::lacks()} - that one asks about Ukrainian alone and is the lighter illness.
     */
    public static function isNameless(CatalogueProductVariant $variant): bool
    {
        return ! RentalChoiceSource::isNamed($variant);
    }

    /**
     * P-579, the owner's narrowing of 2026-11-01: NOTHING IS TYPED - the raw name row is empty, or there is none, in
     * every language. Asked BEFORE the composer, not after.
     *
     * This is the narrower of two neighbours, and the difference is the whole of the owner's decision. Measured on
     * dev 01.11: {@see self::isNameless()} finds 157 variants, of which only 4 are blank (ids 310-313); the other
     * 153 have text - «б/у», «Стан: новий» - which the one composer (P-40) strips because the state is shown in its
     * own column. Those 153 are the lighter illness: something WAS typed, it is visible and it is fixed by ordinary
     * translating. The hole the owner wants to see is where nobody typed anything, and a list of 157 would drown it.
     */
    public static function isBlank(CatalogueProductVariant $variant): bool
    {
        $variant->loadMissing('translations');

        return $variant->translations
            ->every(fn ($row): bool => $row->name === null || trim((string) $row->name) === '');
    }

    /**
     * The product's own variants with no name typed in any language, in the catalogue's order. Read off the ROW's
     * loaded relation, never from a catalogue-wide list: a table asks this for every row it draws, and a count that
     * costs a query per row would grow the list's queries with its length - which `AdminListsTest` measures and
     * refuses.
     *
     * @return list<CatalogueProductVariant>
     */
    public static function blankOf(CatalogueProduct $product): array
    {
        $product->loadMissing('variants.translations');

        return $product->variants
            ->filter(fn (CatalogueProductVariant $v): bool => self::isBlank($v))
            ->sortBy(fn (CatalogueProductVariant $v): array => [$v->sort, $v->id])
            ->values()->all();
    }

    /**
     * Every product that holds one, for the FILTER - the only reader that needs the catalogue at once. Asked of the
     * data, never written down.
     *
     * @return list<int> product ids
     */
    public static function productsWithBlank(): array
    {
        return CatalogueProductVariant::query()->with('translations')->get()
            ->filter(fn (CatalogueProductVariant $v): bool => self::isBlank($v))
            ->pluck('catalogue_product_id')->unique()->values()->all();
    }

    /** How many of this product's variants have no name typed at all - the number the catalogue list prints. */
    public static function blankCount(CatalogueProduct $product): int
    {
        return count(self::blankOf($product));
    }

    /**
     * P-579: WHICH of them, so the owner can go and name them - the id and the state. The reason is one now, and is
     * said rather than left to be guessed: there is no name text anywhere.
     */
    public static function blankNote(CatalogueProduct $product): string
    {
        $rows = self::blankOf($product);
        if ($rows === []) {
            return '';
        }

        return implode('; ', array_map(
            fn (CatalogueProductVariant $v): string => '#'.$v->getKey().' '
                .($v->condition === VariantCondition::Used ? __('б/в') : __('новий')).' — '.__('назви немає зовсім'),
            $rows,
        ));
    }

    public static function lacks(CatalogueProductVariant $variant): bool
    {
        $name = $variant->translations->firstWhere('locale', 'uk')?->name;

        return $name === null || trim($name) === '';
    }

    /** The product card: the used rows (the specimens the park can name) that lack a Ukrainian name. */
    public static function productSentence(CatalogueProduct $product): string
    {
        $product->loadMissing('variants.translations');
        $used = $product->variants
            ->filter(fn (CatalogueProductVariant $v): bool => $v->condition === VariantCondition::Used)
            ->sortBy(fn (CatalogueProductVariant $v): array => [$v->sort, $v->id])->values();

        if ($used->isEmpty()) {
            return '';
        }

        $lacking = $used->filter(fn (CatalogueProductVariant $v): bool => self::lacks($v));
        if ($lacking->isEmpty()) {
            return __('Усі б/в-варіанти (:count) мають українську назву.', ['count' => $used->count()]);
        }

        $labels = FleetUnitResource::labelsFor($used);

        return __('Українська назва відсутня у б/в-варіантів: :lacking з :used (:labels). Клієнт побачить їх підпис російською; переклад не вигадується, його вводить людина.', [
            'lacking' => $lacking->count(),
            'used' => $used->count(),
            'labels' => $lacking->map(fn (CatalogueProductVariant $v): string => $labels[$v->id])->implode('; '),
        ]);
    }

    /** The unit card: the same about the variant the unit names, whatever its state. */
    public static function variantSentence(?CatalogueProductVariant $variant): string
    {
        if ($variant === null) {
            return '';
        }
        $variant->loadMissing('translations');
        if (! RentalChoiceSource::isNamed($variant)) {
            return __(self::UNNAMED_VARIANT);
        }
        if (! self::lacks($variant)) {
            return '';
        }

        $label = VariantsBlockPresenter::variantColumnLabel($variant, 'uk');

        return $label !== null
            ? __('У цього варіанта немає української назви: клієнт побачить його підпис російською («:label»). Переклад не вигадується, його вводить людина на картці товару.', ['label' => $label])
            : __('У цього варіанта немає української назви. Переклад не вигадується, його вводить людина на картці товару.');
    }
}
