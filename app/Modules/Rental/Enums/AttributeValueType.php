<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/tasks/P-31-attribute-schema.md, "Таблиці": `catalogue_attributes.value_type`.
 *
 * Carried over from legacy `shop_feature.type` as-is — seven cases, one per
 * value's storage family in the old EAV (`varchar`, `dimension.length`,
 * `boolean`, `color`, `dimension.weight`, `dimension.volume`, `double`,
 * measured `docs/migration/09-product-features.md` section 2). The composite
 * `2d.dimension.length` / `3d.dimension.length` legacy types are deliberately
 * **not** cases here: they have zero links in the rental subset — legacy had
 * already decomposed them into plain `dimension.length` components
 * (`Габаритные размеры.0/.1/.2`) — and the task card explicitly forbids
 * introducing them ("складені `2d.`/`3d.` типи значень не заводимо").
 *
 * Dot-separated case values (`dimension.length` etc.) are legal for a
 * backed string enum even though they cannot be PHP identifiers themselves;
 * only the case *names* (`DimensionLength`) need to be valid identifiers.
 */
enum AttributeValueType: string
{
    case Varchar = 'varchar';
    case Boolean = 'boolean';
    case Color = 'color';
    case Double = 'double';
    case DimensionLength = 'dimension.length';
    case DimensionWeight = 'dimension.weight';
    case DimensionVolume = 'dimension.volume';
}
