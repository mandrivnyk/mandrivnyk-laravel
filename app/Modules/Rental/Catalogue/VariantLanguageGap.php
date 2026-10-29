<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;

/**
 * P-547: which variants have no Ukrainian name, said where a person decides what a customer will see.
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
