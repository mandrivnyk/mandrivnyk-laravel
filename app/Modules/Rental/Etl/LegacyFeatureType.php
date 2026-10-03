<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Enums\AttributeValueType;

/**
 * P-89, docs/tasks/P-89-features-etl.md: how the nine legacy
 * `shop_feature.type` values map onto `AttributeValueType` (ADR 0022 /
 * P-31). One definition, used by the importer and — independently of what
 * the importer wrote — by the reconciler, so the two cannot disagree about
 * which legacy rows are carried over.
 *
 * Seven of the nine map one-to-one. `2d.dimension.length` and
 * `3d.dimension.length` do **not**: P-31 forbids them as value types, and the
 * legacy data confirms why they are not needed *for values* — these six rows
 * are containers with zero links (measured 2026-10-03), the numbers live on
 * their `dimension.length` components (`<code>.0`, `.1`, `.2`). They are not
 * carried over; see `FeatureImporter` and the card's report for what that
 * leaves open (the container carries the type -> field link, the components
 * carry none).
 */
final class LegacyFeatureType
{
    /** The container types P-31 does not model. */
    public static function isComposite(?string $type): bool
    {
        return $type !== null && preg_match('/^[23]d\./', $type) === 1;
    }

    public static function valueType(?string $type): ?AttributeValueType
    {
        if ($type === null || self::isComposite($type)) {
            return null;
        }

        return AttributeValueType::tryFrom($type);
    }

    /**
     * Legacy keeps a dimension value in whatever unit was typed plus
     * `value_base_unit`; measured 2026-10-03 the base is metres, kilograms
     * and litres (cm -> x0.01, mm -> x0.001, g -> x0.001, m/kg/l -> x1). That
     * is the unit `value_numeric` is expressed in, so it is the attribute's
     * canonical unit (P-31 deviation 8).
     */
    public static function baseUnit(?string $type): ?string
    {
        return match ($type) {
            'dimension.length' => 'm',
            'dimension.weight' => 'kg',
            'dimension.volume' => 'l',
            default => null,
        };
    }

    /** `razmer_pola_komnaty.1` -> 1, only for a component (has a legacy parent). */
    public static function componentIndex(string $code, mixed $parentId): ?int
    {
        if ($parentId === null || (int) $parentId === 0) {
            return null;
        }

        return preg_match('/\.(\d)$/', $code, $m) === 1 ? (int) $m[1] : null;
    }

    /** Display text of a dimension/double value: `5.6 kg`, `100 cm`, `3`. */
    public static function displayNumber(float $value, ?string $unit = null): string
    {
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        if ($text === '' || $text === '-0') {
            $text = '0';
        }

        return ($unit !== null && $unit !== '') ? $text.' '.$unit : $text;
    }
}
