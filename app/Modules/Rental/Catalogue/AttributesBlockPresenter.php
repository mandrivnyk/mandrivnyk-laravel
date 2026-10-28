<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * docs/tasks/P-300-two-thousand-values-that-nobody-can-see.md, ADR 0022 and
 * ADR 0029: the read-only "Характеристики" block of the catalogue product's
 * card. Nothing here writes, and nothing here is a form field: the block is
 * a `View`, so saving the product cannot dehydrate it back.
 *
 * Built from our own tables only (no legacy at runtime). Constant number of
 * queries regardless of how many values the product has: the product's
 * values with their options, attributes, parents and variants, then the
 * type's attribute list.
 *
 * Four places where it would be easy to lie, each handled on purpose:
 *
 *  - several values on one characteristic (160 pairs on dev, up to 13):
 *    all of them are listed, none is "the" value;
 *  - a value that belongs to a variant (133 of 2 694) is kept apart from the
 *    product's own values and carries the variant's article, so the screen
 *    never says the product has a value that only one variant has;
 *  - a composite (`parent_id`, P-95) is one row under the container's name;
 *    its components are read in `component_index` order and joined into one
 *    measurement ("50 cm × 34 cm × 29 cm") per scope (product or variant);
 *  - the canonical `unit` of an attribute is appended only to a bare number.
 *    In the data every dimension option already carries its own unit in the
 *    text ("0.8 kg"), so appending would print "0.8 kg kg".
 *
 * Names follow the order already in force in the catalogue (RentalCatalogue
 * product names): ru, then uk; a name in neither locale shows the code.
 *
 * P-306: the storefront reads the same block in the visitor's language. `build()` takes an
 * optional `$locale`; given, that language goes first and the other one is the fallback,
 * otherwise nothing changes (ru, then uk). Every entry also carries `variantId`, so a caller that
 * words the "belongs to one variant" mark itself (the storefront, in two languages) need not
 * parse the admin's Ukrainian `variant` label.
 * A value's text follows the same order and ends at the option's own base
 * `value`. "Не указано" is never invented: a characteristic with no rows is
 * counted as unfilled, not printed.
 */
class AttributesBlockPresenter
{
    private const SEPARATOR = ' × ';

    /**
     * @param  ?string  $locale  `uk` or `ru` to put that language first; `null` keeps the admin's order
     * @return array{
     *     typeName: ?string,
     *     hasType: bool,
     *     rows: array<int, array{name: string, outsideType: bool, entries: array<int, array{text: string, variant: ?string, variantId: ?int}>}>,
     *     unfilled: ?int,
     *     typeAttributes: ?int,
     *     valueCount: int,
     * }
     */
    public static function build(CatalogueProduct $product, ?string $locale = null): array
    {
        $order = self::order($locale);
        $type = $product->type()->with('translations')->first();

        $values = $product->attributeValues()
            ->with(['attribute.translations', 'attribute.parent.translations', 'option.translations', 'variant.translations'])
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->filter(fn (CatalogueAttributeValue $value) => $value->option !== null)
            ->values();

        /** @var Collection<int, CatalogueAttribute> $typeAttributes */
        $typeAttributes = $type !== null ? $type->attributes()->with('translations')->get() : collect();

        $byRow = $values->groupBy(fn (CatalogueAttributeValue $value) => $value->attribute->parent_id ?? $value->catalogue_attribute_id);

        $rows = [];
        $inType = [];
        $unfilled = 0;

        foreach ($typeAttributes as $attribute) {
            $inType[$attribute->id] = true;
            $mine = $byRow->get($attribute->id);

            if ($mine === null) {
                $unfilled++;

                continue;
            }

            $rows[] = self::row($attribute, $mine, false, $order);
        }

        // Values of a characteristic the product's type does not list (3 on dev):
        // dropping them would hide data, so they follow, marked as such.
        $outside = $byRow->reject(fn ($_, $id) => isset($inType[$id]))
            ->sortBy(fn (Collection $group) => [$group->first()->attribute->sort, $group->first()->attribute->parent_id ?? $group->first()->catalogue_attribute_id]);

        foreach ($outside as $group) {
            $first = $group->first()->attribute;
            $rows[] = self::row($first->parent ?? $first, $group, true, $order);
        }

        return [
            'typeName' => $type !== null ? self::name($type->translations, $type->code, $order) : null,
            'hasType' => $type !== null,
            'rows' => $rows,
            'unfilled' => $type !== null ? $unfilled : null,
            'typeAttributes' => $type !== null ? $typeAttributes->count() : null,
            'valueCount' => $values->count(),
        ];
    }

    /**
     * @param  Collection<int, CatalogueAttributeValue>  $values
     * @param  list<string>  $order
     * @return array{name: string, outsideType: bool, entries: array<int, array{text: string, variant: ?string, variantId: ?int}>}
     */
    private static function row(CatalogueAttribute $attribute, Collection $values, bool $outsideType, array $order): array
    {
        $entries = [];

        // The product's own values first, then each variant's, in variant order.
        $scopes = $values->groupBy(fn (CatalogueAttributeValue $v) => $v->catalogue_product_variant_id ?? 0)
            ->sortBy(fn (Collection $group, $variantId) => $variantId === 0 ? [0, 0, 0] : [1, $group->first()->variant->sort, $variantId]);

        foreach ($scopes as $variantId => $scoped) {
            $label = $variantId === 0 ? null : self::variantLabel($scoped->first());

            foreach (self::texts($scoped, $order) as $text) {
                $entries[] = ['text' => $text, 'variant' => $label, 'variantId' => $variantId === 0 ? null : (int) $variantId];
            }
        }

        return [
            'name' => self::name($attribute->translations, $attribute->code, $order),
            'outsideType' => $outsideType,
            'entries' => $entries,
        ];
    }

    /**
     * One text per value; for a composite one text per measurement: the k-th
     * value of every component, components in `component_index` order.
     *
     * @param  Collection<int, CatalogueAttributeValue>  $scoped
     * @param  list<string>  $order
     * @return array<int, string>
     */
    private static function texts(Collection $scoped, array $order): array
    {
        if ($scoped->first()->attribute->parent_id === null) {
            return $scoped->map(fn (CatalogueAttributeValue $v) => self::valueText($v, $order))->all();
        }

        $perComponent = $scoped
            ->groupBy('catalogue_attribute_id')
            ->sortBy(fn (Collection $group) => [$group->first()->attribute->component_index, $group->first()->catalogue_attribute_id])
            ->values();

        $measurements = [];
        $count = $perComponent->max(fn (Collection $group) => $group->count());

        for ($k = 0; $k < $count; $k++) {
            $parts = $perComponent
                ->map(fn (Collection $group) => $group->values()->get($k))
                ->filter()
                ->map(fn (CatalogueAttributeValue $v) => self::valueText($v, $order));

            $measurements[] = $parts->implode(self::SEPARATOR);
        }

        return $measurements;
    }

    /**
     * @param  list<string>|null  $order  languages, first wins; `null` is the admin's ru, uk
     */
    public static function valueText(CatalogueAttributeValue $value, ?array $order = null): string
    {
        $option = $value->option;
        $text = null;
        foreach ($order ?? self::order(null) as $locale) {
            $text ??= $option->translations->firstWhere('locale', $locale)?->value;
        }
        $text ??= $option->value;

        // The attribute's canonical unit goes only on a bare number: when the
        // option carries its own unit, or the text already ends in a word, it
        // is already inside the text (in legacy it usually is).
        $unit = $value->attribute->unit;
        if ($unit !== null && $unit !== '' && $option->unit === null && preg_match('/\d\s*$/u', $text) === 1) {
            $text .= ' '.$unit;
        }

        return $text;
    }

    private static function variantLabel(CatalogueAttributeValue $value): string
    {
        $variant = $value->variant;
        $article = ($variant->article ?? '') !== '' ? $variant->article : 'без артикула';
        $condition = $variant->condition === VariantCondition::Used ? 'б/в' : 'новий';

        // On dev five variants of one product share the article "Denali 70": the
        // article alone would label five different variants identically.
        $name = VariantsBlockPresenter::displayName($variant);

        return "артикул {$article}, {$condition}".($name !== null && $name !== '' ? " ({$name})" : '');
    }

    /**
     * @return list<string> the languages to try, first wins
     */
    private static function order(?string $locale): array
    {
        return match ($locale) {
            'uk' => ['uk', 'ru'],
            'ru' => ['ru', 'uk'],
            default => ['ru', 'uk'],
        };
    }

    /**
     * @param  Collection<int, Model>  $translations
     * @param  list<string>  $order
     */
    private static function name(Collection $translations, string $code, array $order): string
    {
        foreach ($order as $locale) {
            $name = $translations->firstWhere('locale', $locale)?->name;
            if ($name !== null && $name !== '') {
                return $name;
            }
        }

        return $code;
    }
}
