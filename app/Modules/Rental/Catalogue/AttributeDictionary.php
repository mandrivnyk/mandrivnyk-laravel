<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Enums\AttributeValueType;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-301-the-dictionary-of-attributes-has-no-screen.md: what the read-only screen of the characteristics shows,
 * read in a fixed number of queries (whatever the number of rows) and never written to.
 *
 * Two views of the same rows: the list of characteristics (`attributes()`) and the types with their characteristics in the
 * order of `catalogue_type_attribute.sort` (`types()`). The name is taken the way the catalogue takes it: `ru`, then `uk`
 * (see RentalCatalogue::productDisplayName); the code when neither exists.
 *
 * The helper is deliberately this screen's own (P-301 and P-300 read the same tables; merging the two is a decision for
 * later, not a side effect of one of them).
 *
 * A container (`2d.`/`3d.dimension.length`, P-95) carries no value of its own; the numbers sit on its components. So for a
 * container `products` is 0 by the rule of the schema and `componentProducts` says on how many products its components
 * have values, otherwise the six containers would read as six broken rows.
 */
final class AttributeDictionary
{
    /** value_type => the word the screen shows */
    public static function typeLabel(AttributeValueType $type): string
    {
        return match ($type) {
            AttributeValueType::Varchar => __('текст'),
            AttributeValueType::Boolean => __('так / ні'),
            AttributeValueType::Color => __('колір'),
            AttributeValueType::Double => __('число'),
            AttributeValueType::DimensionLength => __('довжина'),
            AttributeValueType::DimensionWeight => __('вага'),
            AttributeValueType::DimensionVolume => __('обʼєм'),
            AttributeValueType::Dimension2dLength => __('складена: 2 довжини'),
            AttributeValueType::Dimension3dLength => __('складена: 3 довжини'),
        };
    }

    /**
     * @return list<array{id:int,code:string,name:string,type:AttributeValueType,typeLabel:string,unit:?string,types:int,products:int,isContainer:bool,componentProducts:?int,components:int,parentName:?string,componentIndex:?int}>
     */
    public static function attributes(): array
    {
        $rows = DB::table('catalogue_attributes')->orderBy('sort')->orderBy('id')->get();
        $names = self::names('catalogue_attribute_translations', 'catalogue_attribute_id');
        $types = DB::table('catalogue_type_attribute')
            ->select('catalogue_attribute_id', DB::raw('count(*) as c'))
            ->groupBy('catalogue_attribute_id')->pluck('c', 'catalogue_attribute_id');
        $products = DB::table('catalogue_attribute_values')
            ->select('catalogue_attribute_id', DB::raw('count(distinct catalogue_product_id) as c'))
            ->groupBy('catalogue_attribute_id')->pluck('c', 'catalogue_attribute_id');
        $componentProducts = DB::table('catalogue_attribute_values as v')
            ->join('catalogue_attributes as a', 'a.id', '=', 'v.catalogue_attribute_id')
            ->whereNotNull('a.parent_id')
            ->select('a.parent_id as parent_attribute_id', DB::raw('count(distinct v.catalogue_product_id) as c'))
            ->groupBy('a.parent_id')->pluck('c', 'parent_attribute_id');
        $components = $rows->whereNotNull('parent_id')->countBy('parent_id');

        $byId = $rows->keyBy('id');
        $result = [];
        foreach ($rows as $row) {
            $type = AttributeValueType::from($row->value_type);
            $result[] = [
                'id' => (int) $row->id,
                'code' => $row->code,
                'name' => $names[$row->id] ?? $row->code,
                'type' => $type,
                'typeLabel' => self::typeLabel($type),
                'unit' => ($row->unit ?? '') === '' ? null : $row->unit,
                'types' => (int) ($types[$row->id] ?? 0),
                'products' => (int) ($products[$row->id] ?? 0),
                'isContainer' => $type->isContainer(),
                'componentProducts' => $type->isContainer() ? (int) ($componentProducts[$row->id] ?? 0) : null,
                'components' => (int) ($components[$row->id] ?? 0),
                'parentName' => $row->parent_id === null ? null : ($names[$row->parent_id] ?? $byId[$row->parent_id]->code ?? null),
                'componentIndex' => $row->component_index === null ? null : (int) $row->component_index,
            ];
        }

        return $result;
    }

    /**
     * Types in their own order, each with the characteristics it serves in the order of the pair (`sort`, then id).
     *
     * @return list<array{id:int,name:string,products:int,attributes:list<array{id:int,code:string,name:string,typeLabel:string,unit:?string,isContainer:bool,sort:int}>}>
     */
    public static function types(): array
    {
        $types = DB::table('catalogue_product_types')->orderBy('sort')->orderBy('id')->get();
        $typeNames = self::names('catalogue_product_type_translations', 'catalogue_product_type_id');
        $products = DB::table('catalogue_products')->whereNotNull('catalogue_product_type_id')
            ->select('catalogue_product_type_id', DB::raw('count(*) as c'))
            ->groupBy('catalogue_product_type_id')->pluck('c', 'catalogue_product_type_id');
        $attributeNames = self::names('catalogue_attribute_translations', 'catalogue_attribute_id');
        $links = DB::table('catalogue_type_attribute as t')
            ->join('catalogue_attributes as a', 'a.id', '=', 't.catalogue_attribute_id')
            ->orderBy('t.sort')->orderBy('a.id')
            ->get(['t.catalogue_product_type_id as type_id', 't.sort as pair_sort', 'a.id as attribute_id', 'a.code', 'a.value_type', 'a.unit'])
            ->groupBy('type_id');

        $result = [];
        foreach ($types as $type) {
            $result[] = [
                'id' => (int) $type->id,
                'name' => $typeNames[$type->id] ?? ($type->code ?? "#{$type->id}"),
                'products' => (int) ($products[$type->id] ?? 0),
                'attributes' => ($links[$type->id] ?? collect())->map(function ($link) use ($attributeNames): array {
                    $valueType = AttributeValueType::from($link->value_type);

                    return [
                        'id' => (int) $link->attribute_id,
                        'code' => $link->code,
                        'name' => $attributeNames[$link->attribute_id] ?? $link->code,
                        'typeLabel' => self::typeLabel($valueType),
                        'unit' => ($link->unit ?? '') === '' ? null : $link->unit,
                        'isContainer' => $valueType->isContainer(),
                        'sort' => (int) $link->pair_sort,
                    ];
                })->values()->all(),
            ];
        }

        return $result;
    }

    /** When the rows were last written: the snapshot's age, as the data itself says it. */
    public static function snapshotAt(): ?string
    {
        $at = DB::table('catalogue_attributes')->max('updated_at');

        return $at === null ? null : (string) $at;
    }

    /**
     * id => name, `ru` first and `uk` as the fallback.
     *
     * @return array<int, string>
     */
    private static function names(string $table, string $foreignKey): array
    {
        $names = [];
        foreach (['uk', 'ru'] as $locale) {
            foreach (DB::table($table)->where('locale', $locale)->where('name', '!=', '')->pluck('name', $foreignKey) as $id => $name) {
                $names[(int) $id] = $name;
            }
        }

        return $names;
    }
}
