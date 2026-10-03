<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/tasks/P-31-attribute-schema.md, "Таблиці": `catalogue_attributes.value_type`.
 *
 * Carried over from legacy `shop_feature.type` as-is: seven value types, one per
 * storage family of the old EAV (measured `docs/migration/09-product-features.md`
 * section 2), plus — since P-95 — the two container types `2d.`/`3d.dimension.length`.
 * A container has zero values of its own (zero links in all of legacy); it is a
 * statement that its components are one measurement, so it stays a container
 * instead of being dissolved into unrelated lengths.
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

    /**
     * P-95: containers. A container carries no value of its own: it states
     * that its components (`parent_id` / `component_index`) are **one
     * measurement** ("floor 2.1 x 2.1 m"). Its type -> field link is the one
     * legacy has; the numbers live on the `dimension.length` components.
     */
    case Dimension2dLength = '2d.dimension.length';
    case Dimension3dLength = '3d.dimension.length';

    public function isContainer(): bool
    {
        return $this === self::Dimension2dLength || $this === self::Dimension3dLength;
    }
}
