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
        return $count <= 0 ? '' : 'У списку немає б/в-рядків без назви ('.$count.'): їх неможливо прочитати. '
            .'Назвіть їх на картці товару, у блоці варіантів, — тоді вони зʼявляться тут.';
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
     * The product's own variants that no customer can read, in the catalogue's order. Read off the ROW's loaded
     * relation, never from a catalogue-wide list: a table asks this for every row it draws, and a count that costs a
     * query per row would grow the list's queries with its length - which `AdminListsTest` measures and refuses.
     *
     * @return list<CatalogueProductVariant>
     */
    public static function namelessOf(CatalogueProduct $product): array
    {
        $product->loadMissing('variants.translations');

        return $product->variants
            ->filter(fn (CatalogueProductVariant $v): bool => self::isNameless($v))
            ->sortBy(fn (CatalogueProductVariant $v): array => [$v->sort, $v->id])
            ->values()->all();
    }

    /**
     * Every product that holds one, for the FILTER - the only reader that needs the catalogue at once. Measured on
     * dev 2026-11-01: 157 of 597 variants across 99 products; 4 of them carry no name text at all (ids 310-313), the
     * other 153 are «named» by their STATE alone («б/у», «Стан: новий»), which the one composer strips because the
     * state is shown in its own column (P-40). Asked of the data, never written down.
     *
     * @return list<int> product ids
     */
    public static function productsWithNameless(): array
    {
        return CatalogueProductVariant::query()->with('translations')->get()
            ->filter(fn (CatalogueProductVariant $v): bool => self::isNameless($v))
            ->pluck('catalogue_product_id')->unique()->values()->all();
    }

    /** How many of this product's variants no customer can read - the number the catalogue list prints (P-579). */
    public static function namelessCount(CatalogueProduct $product): int
    {
        return count(self::namelessOf($product));
    }

    /**
     * P-579: WHICH of them, so the owner can go and name them - the id, the state, and why it reads as nameless. The
     * raw name is quoted when there is one: «б/у» tells the owner at once that the row says nothing but its state.
     */
    public static function namelessNote(CatalogueProduct $product): string
    {
        $rows = self::namelessOf($product);
        if ($rows === []) {
            return '';
        }

        return implode('; ', array_map(function (CatalogueProductVariant $v): string {
            $state = $v->condition === VariantCondition::Used ? 'б/в' : 'новий';
            $raw = '';
            foreach (['uk', 'ru'] as $locale) {
                $name = $v->translations->firstWhere('locale', $locale)?->name;
                if ($name !== null && trim($name) !== '') {
                    $raw = $name;
                    break;
                }
            }

            return '#'.$v->getKey().' '.$state.' — '.($raw === '' ? 'назви немає зовсім' : 'лише стан: «'.trim($raw).'»');
        }, $rows));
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
            return 'Усі б/в-варіанти ('.$used->count().') мають українську назву.';
        }

        $labels = FleetUnitResource::labelsFor($used);

        return 'Українська назва відсутня у б/в-варіантів: '.$lacking->count().' з '.$used->count()
            .' ('.$lacking->map(fn (CatalogueProductVariant $v): string => $labels[$v->id])->implode('; ').'). '
            .'Клієнт побачить їх підпис російською; переклад не вигадується, його вводить людина.';
    }

    /** The unit card: the same about the variant the unit names, whatever its state. */
    public static function variantSentence(?CatalogueProductVariant $variant): string
    {
        if ($variant === null) {
            return '';
        }
        $variant->loadMissing('translations');
        if (! RentalChoiceSource::isNamed($variant)) {
            return self::UNNAMED_VARIANT;
        }
        if (! self::lacks($variant)) {
            return '';
        }

        $label = VariantsBlockPresenter::variantColumnLabel($variant, 'uk');

        return 'У цього варіанта немає української назви'.($label !== null ? ': клієнт побачить його підпис російською («'.$label.'»)' : '')
            .'. Переклад не вигадується, його вводить людина на картці товару.';
    }
}
