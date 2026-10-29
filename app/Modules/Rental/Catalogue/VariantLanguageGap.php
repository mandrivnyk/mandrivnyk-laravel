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
        if (! self::lacks($variant)) {
            return '';
        }

        $label = VariantsBlockPresenter::variantColumnLabel($variant, 'uk');

        return 'У цього варіанта немає української назви'.($label !== null ? ': клієнт побачить його підпис російською («'.$label.'»)' : '')
            .'. Переклад не вигадується, його вводить людина на картці товару.';
    }
}
