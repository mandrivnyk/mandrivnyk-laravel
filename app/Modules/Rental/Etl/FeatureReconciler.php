<?php

namespace App\Modules\Rental\Etl;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:features:verify` — docs/tasks/P-89-features-etl.md,
 * "Готово, коли". Every expectation is rebuilt from the legacy database by
 * the card's rules and never read back from what the importer wrote
 * (P-47: an expectation taken from our own table agrees with it by
 * construction). Where the importer builds a display string (`5.6 kg`) the
 * check parses ours back into number and unit and compares those to the
 * legacy columns, rather than re-running the importer's formatter.
 *
 * What it checks, in the order printed:
 *  - COUNT on both sides for types, attributes (and per value type), type->
 *    attribute links, dictionary options (per family), option translations,
 *    attribute translations, value rows (product-level and variant-level);
 *  - the sums of the numeric fields — `value_numeric` (base unit), the
 *    colour code, link sort — there is no money in this card;
 *  - Cyrillic, byte for byte, with `LIKE BINARY`, row by row (the legacy
 *    collation treats `Ñ` as `N`): type names, attribute codes and names,
 *    option texts, Ukrainian names and values;
 *  - the three boolean states, the multi-valued pairs, the corrupted colour
 *    names, as numbers;
 *  - the whole set of value rows, compared as keys in both directions, so a
 *    swapped value cannot hide behind equal counts.
 *
 * Not reconciled here: products, variants and prices belong to the earlier
 * cards' reconcilers; this one only prints their counts and the price sum so
 * a before/after comparison is possible, and counts `catalogue_products`
 * rows that carry a type.
 */
class FeatureReconciler
{
    public function __construct(private readonly LegacyFeatureSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $products = $this->legacy->products();
        $types = $this->legacy->types();
        $features = $this->legacy->features();
        $typeFeatures = $this->legacy->typeFeatures();
        $dictionary = $this->legacy->dictionary();
        $links = $this->legacy->links();
        $featureUk = $this->legacy->featureUkNames();
        $valueUk = $this->legacy->valueUkNames();

        $carried = $features->filter(fn ($f) => LegacyFeatureType::valueType($f->type) !== null)->keyBy('id');
        $composites = $features->filter(fn ($f) => LegacyFeatureType::isComposite($f->type));

        $this->checkTypes($report, $products, $types);
        $this->checkAttributes($report, $carried, $composites, $featureUk);
        $this->checkTypeAttributes($report, $typeFeatures, $carried);
        $this->checkOptions($report, $carried, $dictionary, $valueUk);
        $this->checkValues($report, $products, $carried, $typeFeatures, $links);
        $this->checkBooleanStates($report, $products, $carried, $typeFeatures, $links);
        $this->checkMultiple($report, $links);
        $this->checkCorruptedColours($report, $carried, $dictionary);
        $this->reportUntouched($report);

        return $report;
    }

    private function checkTypes(ReconciliationReport $report, Collection $products, Collection $types): void
    {
        $report->info('-- Типи товарів --');
        $owned = fn () => DB::table('catalogue_product_types')->whereNotNull('legacy_id');

        $report->check('catalogue_product_types (COUNT)', $types->count(), $owned()->count());
        $report->check('catalogue_product_types: сума sort', $types->sum(fn ($t) => (int) $t->sort), (int) $owned()->sum('sort'));

        $names = [];
        foreach ($types as $t) {
            $names[(int) $t->id] = $this->blankToNull($t->name) === null ? null : $t->name;
        }
        $this->checkText(
            $report, 'catalogue_product_type_translations.name (ru)',
            array_filter($names, fn ($v) => $v !== null),
            fn (int $legacyId) => DB::table('catalogue_product_type_translations as tr')
                ->join('catalogue_product_types as t', 't.id', '=', 'tr.catalogue_product_type_id')
                ->where('t.legacy_id', $legacyId)->where('tr.locale', 'ru'),
            'tr.name',
            DB::table('catalogue_product_type_translations as tr')
                ->join('catalogue_product_types as t', 't.id', '=', 'tr.catalogue_product_type_id')
                ->whereNotNull('t.legacy_id')->where('tr.locale', 'ru'),
        );
        $report->check(
            'catalogue_product_type_translations (uk): рядків',
            0,
            DB::table('catalogue_product_type_translations')->where('locale', 'uk')->count(),
        );

        // Products: how many carry a type, by the legacy product -> type.
        $expectedTyped = $products->filter(fn ($p) => $p->type_id !== null && (int) $p->type_id !== 0)->count();
        $report->check(
            'catalogue_products з типом (COUNT)',
            $expectedTyped,
            DB::table('catalogue_products')->whereNotNull('legacy_id')->whereNotNull('catalogue_product_type_id')->count(),
        );

        $legacyTypeOfProduct = $products->mapWithKeys(fn ($p) => [(int) $p->id => (int) $p->type_id])->all();
        $ours = DB::table('catalogue_products as p')
            ->join('catalogue_product_types as t', 't.id', '=', 'p.catalogue_product_type_id')
            ->whereNotNull('p.legacy_id')
            ->select('p.legacy_id as product_legacy_id', 't.legacy_id as type_legacy_id')
            ->get()->mapWithKeys(fn ($r) => [(int) $r->product_legacy_id => (int) $r->type_legacy_id])->all();
        $wrong = [];
        foreach ($legacyTypeOfProduct as $productId => $typeId) {
            if (($ours[$productId] ?? null) !== $typeId) {
                $wrong[] = $productId;
            }
        }
        $report->check('catalogue_products: тип збігається з легасі', count($legacyTypeOfProduct), count($legacyTypeOfProduct) - count($wrong));
        if ($wrong !== []) {
            $report->info('  розбіжність, legacy_id товарів: '.implode(', ', $wrong));
        }
    }

    private function checkAttributes(ReconciliationReport $report, Collection $carried, Collection $composites, array $featureUk): void
    {
        $report->info('-- Характеристики --');
        $owned = fn () => DB::table('catalogue_attributes')->whereNotNull('legacy_id');

        $report->check('catalogue_attributes (COUNT)', $carried->count(), $owned()->count());
        $this->checkContainers($report, $carried, $composites);

        foreach (['varchar', 'boolean', 'color', 'double', 'dimension.length', 'dimension.weight', 'dimension.volume', '2d.dimension.length', '3d.dimension.length'] as $type) {
            $report->check(
                "catalogue_attributes[{$type}] (COUNT)",
                $carried->where('type', $type)->count(),
                $owned()->where('value_type', $type)->count(),
            );
        }

        $report->check('catalogue_attributes: is_selectable', $carried->filter(fn ($f) => (int) $f->selectable !== 0)->count(), $owned()->where('is_selectable', true)->count());
        $report->check('catalogue_attributes: is_multiple', $carried->filter(fn ($f) => (int) $f->multiple !== 0)->count(), $owned()->where('is_multiple', true)->count());
        foreach (['public', 'hidden', 'private'] as $status) {
            $report->check("catalogue_attributes[status={$status}]", $carried->where('status', $status)->count(), $owned()->where('status', $status)->count());
        }
        $report->check(
            'catalogue_attributes: компонентів (component_index)',
            $carried->filter(fn ($f) => $f->parent_id !== null && (int) $f->parent_id !== 0)->count(),
            $owned()->whereNotNull('component_index')->count(),
        );
        $report->check('catalogue_attributes: unit (канонічна, непорожніх)', $carried->filter(fn ($f) => LegacyFeatureType::baseUnit($f->type) !== null)->count(), $owned()->whereNotNull('unit')->count());

        $this->checkText(
            $report, 'catalogue_attributes.code',
            $carried->mapWithKeys(fn ($f) => [(int) $f->id => $f->code])->all(),
            fn (int $legacyId) => DB::table('catalogue_attributes')->where('legacy_id', $legacyId),
            'code',
            DB::table('catalogue_attributes')->whereNotNull('legacy_id'),
        );

        $ru = $carried->mapWithKeys(fn ($f) => [(int) $f->id => $this->blankToNull($f->name) === null ? null : $f->name])->filter(fn ($v) => $v !== null)->all();
        $uk = array_intersect_key($featureUk, $carried->all());
        $translationScope = fn (string $locale) => DB::table('catalogue_attribute_translations as tr')
            ->join('catalogue_attributes as a', 'a.id', '=', 'tr.catalogue_attribute_id')
            ->whereNotNull('a.legacy_id')->where('tr.locale', $locale);
        $translationRow = fn (string $locale) => fn (int $legacyId) => $translationScope($locale)->where('a.legacy_id', $legacyId);

        $this->checkText($report, 'catalogue_attribute_translations.name (ru)', $ru, $translationRow('ru'), 'tr.name', $translationScope('ru'));
        $this->checkText($report, 'catalogue_attribute_translations.name (uk)', $uk, $translationRow('uk'), 'tr.name', $translationScope('uk'));
        $report->check('catalogue_attribute_translations (uk) порожніх рядків', 0, DB::table('catalogue_attribute_translations')->where('locale', 'uk')->where('name', '')->count());
    }

    /**
     * P-95. A container is a real attribute with no values of its own: the
     * statement that its components are one measurement. Having zero values is
     * what it looks like, so it is never reported as "an attribute without
     * values"; what is checked instead is that it knows exactly the components
     * legacy gives it, in the order of their suffix, and that the components
     * themselves all stayed.
     */
    private function checkContainers(ReconciliationReport $report, Collection $carried, Collection $containers): void
    {
        $report->info('-- 2d/3d-контейнери --');

        $components = $carried->filter(fn ($f) => $f->parent_id !== null && (int) $f->parent_id !== 0);
        $report->check('контейнерів (COUNT)', $containers->count(), DB::table('catalogue_attributes')->whereNotNull('legacy_id')->whereIn('value_type', ['2d.dimension.length', '3d.dimension.length'])->count());
        $report->check('компонентів, що лишилися на місці (COUNT)', $components->count(), DB::table('catalogue_attributes')->whereNotNull('legacy_id')->whereNotNull('component_index')->count());
        $report->check('компонентів із контейнером (parent_id не NULL) (COUNT)', $components->count(), DB::table('catalogue_attributes')->whereNotNull('legacy_id')->whereNotNull('parent_id')->count());
        $report->check('контейнерів без власного parent_id', $containers->count(), DB::table('catalogue_attributes')->whereNotNull('legacy_id')->whereIn('value_type', ['2d.dimension.length', '3d.dimension.length'])->whereNull('parent_id')->count());

        $want = $components->mapWithKeys(fn ($f) => [(int) $f->parent_id.'|'.(int) $f->id => LegacyFeatureType::componentIndex($f->code, $f->parent_id)])->all();
        $have = DB::table('catalogue_attributes as c')
            ->join('catalogue_attributes as p', 'p.id', '=', 'c.parent_id')
            ->whereNotNull('c.legacy_id')->whereNotNull('p.legacy_id')
            ->select('p.legacy_id as container_legacy_id', 'c.legacy_id as component_legacy_id', 'c.component_index as idx')
            ->get()->mapWithKeys(fn ($r) => [(int) $r->container_legacy_id.'|'.(int) $r->component_legacy_id => $r->idx === null ? null : (int) $r->idx])->all();
        $this->checkKeySets($report, 'контейнер|компонент і індекс компонента', $want, $have);

        $parentTypes = DB::table('catalogue_attributes as c')
            ->join('catalogue_attributes as p', 'p.id', '=', 'c.parent_id')
            ->whereNotNull('p.legacy_id')->whereNotIn('p.value_type', ['2d.dimension.length', '3d.dimension.length'])->count();
        $report->check('компонентів, чий «контейнер» не є контейнером', 0, $parentTypes);

        $report->info(sprintf(
            '  контейнерів без власних значень: %d (legacy_id: %s) — так і має бути, це не вада',
            $containers->count(), $containers->pluck('id')->implode(', ') ?: '-'
        ));
    }

    private function checkTypeAttributes(ReconciliationReport $report, Collection $typeFeatures, Collection $carried): void
    {
        $report->info('-- Звʼязок «тип → характеристика» --');

        $expected = $typeFeatures->filter(fn ($r) => $carried->has((int) $r->feature_id));
        $containerLinks = $expected->filter(fn ($r) => LegacyFeatureType::isComposite($carried[(int) $r->feature_id]->type));

        $ours = DB::table('catalogue_type_attribute as ta')
            ->join('catalogue_product_types as t', 't.id', '=', 'ta.catalogue_product_type_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'ta.catalogue_attribute_id')
            ->whereNotNull('t.legacy_id')->whereNotNull('a.legacy_id')
            ->select('t.legacy_id as type_legacy_id', 'a.legacy_id as attribute_legacy_id', 'ta.sort as pair_sort')
            ->get();

        $report->check('catalogue_type_attribute (COUNT)', $expected->count(), $ours->count());
        $report->check('catalogue_type_attribute: з них на 2d/3d-контейнері (COUNT)', $containerLinks->count(), $ours->filter(fn ($r) => in_array((int) $r->attribute_legacy_id, $containerLinks->pluck('feature_id')->map(fn ($v) => (int) $v)->all(), true))->count());
        $report->check('catalogue_type_attribute: звʼязків «тип → характеристика» у легасі, яких у нас немає', 0, $typeFeatures->count() - $expected->count());
        $report->check('catalogue_type_attribute: сума sort', $expected->sum(fn ($r) => (int) $r->sort), (int) $ours->sum('pair_sort'));

        $want = $expected->mapWithKeys(fn ($r) => [$r->type_id.'|'.$r->feature_id => (int) $r->sort])->all();
        $have = $ours->mapWithKeys(fn ($r) => [$r->type_legacy_id.'|'.$r->attribute_legacy_id => (int) $r->pair_sort])->all();
        $this->checkKeySets($report, 'catalogue_type_attribute: пари (тип|характеристика) і їхній sort', $want, $have);
    }

    private function checkOptions(ReconciliationReport $report, Collection $carried, Collection $dictionary, array $valueUk): void
    {
        $report->info('-- Словник значень --');
        $owned = fn () => DB::table('catalogue_attribute_value_options as o')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->whereNotNull('o.legacy_id')->whereNotNull('a.legacy_id');

        $booleanFeatures = $carried->where('type', 'boolean');
        $expectedTotal = $dictionary->count() + 2 * $booleanFeatures->count();
        $report->check('catalogue_attribute_value_options (COUNT)', $expectedTotal, $owned()->count());

        foreach (['varchar', 'color', 'double'] as $type) {
            $report->check(
                "catalogue_attribute_value_options[{$type}] (COUNT)",
                $dictionary->filter(fn ($r) => ($carried[(int) $r->feature_id]->type ?? null) === $type)->count(),
                $owned()->where('a.value_type', $type)->count(),
            );
        }
        $report->check(
            'catalogue_attribute_value_options[dimension.*] (COUNT)',
            $dictionary->filter(fn ($r) => str_starts_with($carried[(int) $r->feature_id]->type ?? '', 'dimension.'))->count(),
            $owned()->where('a.value_type', 'like', 'dimension.%')->count(),
        );
        $report->check('catalogue_attribute_value_options[boolean] (COUNT, по два на характеристику)', 2 * $booleanFeatures->count(), $owned()->where('a.value_type', 'boolean')->count());

        // Sums of the numeric fields.
        $numeric = $dictionary->filter(fn ($r) => in_array($carried[(int) $r->feature_id]->type ?? '', ['double'], true) || str_starts_with($carried[(int) $r->feature_id]->type ?? '', 'dimension.'));
        $legacyNumeric = $numeric->sum(fn ($r) => str_starts_with($carried[(int) $r->feature_id]->type, 'dimension.') ? (float) $r->base : (float) $r->value);
        $report->check('catalogue_attribute_value_options: сума value_numeric (у базовій одиниці)', $this->num($legacyNumeric), $this->num((float) $owned()->sum('o.value_numeric')));
        $report->check(
            'catalogue_attribute_value_options: сума color_code',
            (int) $dictionary->filter(fn ($r) => ($carried[(int) $r->feature_id]->type ?? null) === 'color')->sum(fn ($r) => (int) $r->code),
            (int) $owned()->sum('o.color_code'),
        );
        $report->check(
            'catalogue_attribute_value_options: color_code NULL',
            $dictionary->filter(fn ($r) => ($carried[(int) $r->feature_id]->type ?? null) === 'color' && $r->code === null)->count(),
            $owned()->where('a.value_type', 'color')->whereNull('o.color_code')->count(),
        );
        foreach (['cm', 'm', 'mm', 'g', 'kg', 'l'] as $unit) {
            $report->check(
                "catalogue_attribute_value_options[unit={$unit}] (COUNT)",
                $dictionary->filter(fn ($r) => $r->unit === $unit && str_starts_with($carried[(int) $r->feature_id]->type ?? '', 'dimension.'))->count(),
                $owned()->where('o.unit', $unit)->count(),
            );
        }

        // Text: byte for byte, per option, per family.
        $textOptions = $dictionary->filter(fn ($r) => in_array($carried[(int) $r->feature_id]->type ?? '', ['varchar', 'color'], true));
        $texts = $textOptions->mapWithKeys(fn ($r) => [$r->feature_id.'|'.$r->id => (string) $r->value])->all();
        $optionRow = fn (string $key) => $this->optionQuery($key);
        $this->checkText($report, 'catalogue_attribute_value_options.value (varchar, color)', $texts, $optionRow, 'o.value', $owned()->whereIn('a.value_type', ['varchar', 'color']));

        // Numbers, parsed back out of the displayed text.
        $bad = [];
        foreach ($dictionary as $r) {
            $type = $carried[(int) $r->feature_id]->type ?? '';
            if ($type !== 'double' && ! str_starts_with($type, 'dimension.')) {
                continue;
            }
            $o = $this->optionQuery($r->feature_id.'|'.$r->id)->select('o.value as option_text', 'o.unit as option_unit', 'o.value_numeric as option_numeric')->first();
            $parts = $o === null ? [] : explode(' ', $o->option_text);
            $number = $parts[0] ?? null;
            $unit = $parts[1] ?? null;
            $ok = $o !== null
                && is_numeric($number)
                && abs((float) $number - (float) $r->value) < 1e-9
                && ($type === 'double'
                    ? ($o->option_unit === null && $unit === null && abs((float) $o->option_numeric - (float) $r->value) < 1e-9)
                    : ($o->option_unit === $this->blankToNull($r->unit) && $unit === $this->blankToNull($r->unit) && abs((float) $o->option_numeric - (float) $r->base) < 1e-9));
            if (! $ok) {
                $bad[] = $r->feature_id.'|'.$r->id;
            }
        }
        $report->check('catalogue_attribute_value_options: число, одиниця й value_numeric збігаються', $numeric->count(), $numeric->count() - count($bad));
        if ($bad !== []) {
            $report->info('  розбіжність, feature|value legacy_id: '.implode(', ', array_slice($bad, 0, 50)));
        }

        // Option translations.
        $ruExpected = $textOptions->filter(fn ($r) => $this->blankToNull((string) $r->value) !== null)->count() + 2 * $booleanFeatures->count();
        $ukExpected = [];
        foreach ($textOptions as $r) {
            $type = $carried[(int) $r->feature_id]->type;
            $text = $valueUk[$type][(int) $r->id] ?? null;
            if ($text !== null) {
                $ukExpected[$r->feature_id.'|'.$r->id] = $text;
            }
        }
        $translationScope = fn (string $locale) => DB::table('catalogue_attribute_value_option_translations as tr')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'tr.catalogue_attribute_value_option_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->whereNotNull('o.legacy_id')->whereNotNull('a.legacy_id')->where('tr.locale', $locale);

        $report->check('catalogue_attribute_value_option_translations (ru) (COUNT)', $ruExpected, $translationScope('ru')->count());
        $report->check('catalogue_attribute_value_option_translations (uk) (COUNT)', count($ukExpected), $translationScope('uk')->count());
        $this->checkText(
            $report, 'catalogue_attribute_value_option_translations.value (uk)', $ukExpected,
            function (string $key) use ($translationScope) {
                [$featureId, $valueId] = explode('|', $key);

                return $translationScope('uk')->where('a.legacy_id', (int) $featureId)->where('o.legacy_id', (int) $valueId);
            },
            'tr.value',
            $translationScope('uk'),
        );
        $report->check('catalogue_attribute_value_option_translations (uk) порожніх рядків', 0, DB::table('catalogue_attribute_value_option_translations')->where('locale', 'uk')->where('value', '')->count());
    }

    private function checkValues(ReconciliationReport $report, Collection $products, Collection $carried, Collection $typeFeatures, Collection $links): void
    {
        $report->info('-- Значення на товарах --');

        $report->check('catalogue_attribute_values (COUNT)', $links->count(), DB::table('catalogue_attribute_values')->count());
        $report->check(
            'catalogue_attribute_values: на варіанті (sku_id) (COUNT)',
            $links->filter(fn ($l) => $l->sku_id !== null)->count(),
            DB::table('catalogue_attribute_values')->whereNotNull('catalogue_product_variant_id')->count(),
        );
        $report->check(
            'catalogue_attribute_values: на товарі (без варіанта) (COUNT)',
            $links->filter(fn ($l) => $l->sku_id === null)->count(),
            DB::table('catalogue_attribute_values')->whereNull('catalogue_product_variant_id')->count(),
        );
        $report->check(
            'catalogue_attribute_values: товарів зі значеннями',
            $links->pluck('product_id')->unique()->count(),
            DB::table('catalogue_attribute_values')->distinct()->count('catalogue_product_id'),
        );
        $report->check(
            'catalogue_attribute_values: характеристик ужито',
            $links->pluck('feature_id')->unique()->count(),
            DB::table('catalogue_attribute_values')->distinct()->count('catalogue_attribute_id'),
        );
        $report->check(
            'catalogue_attribute_values: значення поза словником своєї характеристики',
            0,
            DB::table('catalogue_attribute_values as v')
                ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'v.catalogue_attribute_value_option_id')
                ->whereColumn('o.catalogue_attribute_id', '<>', 'v.catalogue_attribute_id')->count(),
        );

        $want = [];
        foreach ($links as $l) {
            $want[$l->product_id.'|'.($l->sku_id ?? '-').'|'.$l->feature_id.'|'.$l->feature_value_id] = 1;
        }
        $have = DB::table('catalogue_attribute_values as v')
            ->join('catalogue_products as p', 'p.id', '=', 'v.catalogue_product_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'v.catalogue_attribute_id')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'v.catalogue_attribute_value_option_id')
            ->leftJoin('catalogue_product_variants as pv', 'pv.id', '=', 'v.catalogue_product_variant_id')
            ->select('p.legacy_id as product_legacy_id', 'pv.legacy_id as variant_legacy_id', 'a.legacy_id as attribute_legacy_id', 'o.legacy_id as option_legacy_id')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->product_legacy_id.'|'.($r->variant_legacy_id ?? '-').'|'.$r->attribute_legacy_id.'|'.$r->option_legacy_id => 1])
            ->all();
        $this->checkKeySets($report, 'catalogue_attribute_values: набір (товар|sku|характеристика|значення)', $want, $have);

        // Per value type.
        foreach (['varchar', 'boolean', 'color', 'double', 'dimension.length', 'dimension.weight', 'dimension.volume', '2d.dimension.length', '3d.dimension.length'] as $type) {
            $report->check(
                "catalogue_attribute_values[{$type}] (COUNT)",
                $links->filter(fn ($l) => ($carried[(int) $l->feature_id]->type ?? null) === $type)->count(),
                DB::table('catalogue_attribute_values as v')->join('catalogue_attributes as a', 'a.id', '=', 'v.catalogue_attribute_id')->where('a.value_type', $type)->count(),
            );
        }
    }

    /**
     * "Да / Нет / Не указано". Legacy stores 0 and 1 and nothing for the third
     * state; the expectation for it is the number of (product × boolean
     * feature of its type) pairs that have no row. Ours must have exactly as
     * many pairs without a value row, and the dictionary must offer no third
     * option to be chosen.
     */
    private function checkBooleanStates(ReconciliationReport $report, Collection $products, Collection $carried, Collection $typeFeatures, Collection $links): void
    {
        $report->info('-- Логічні характеристики: три стани --');

        $booleanIds = $carried->where('type', 'boolean')->keys()->map(fn ($v) => (int) $v)->all();
        $booleanLinks = $links->filter(fn ($l) => in_array((int) $l->feature_id, $booleanIds, true));

        $yes = $booleanLinks->filter(fn ($l) => (int) $l->feature_value_id === 1)->count();
        $no = $booleanLinks->filter(fn ($l) => (int) $l->feature_value_id === 0)->count();
        $other = $booleanLinks->count() - $yes - $no;

        $mine = fn (int $legacyOption) => DB::table('catalogue_attribute_values as v')
            ->join('catalogue_attributes as a', 'a.id', '=', 'v.catalogue_attribute_id')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'v.catalogue_attribute_value_option_id')
            ->where('a.value_type', 'boolean')->where('o.legacy_id', $legacyOption)->count();

        $report->check('boolean: Да (1) — рядків', $yes, $mine(1));
        $report->check('boolean: Нет (0) — рядків', $no, $mine(0));
        $report->check('boolean: рядків із будь-яким іншим значенням (у легасі їх немає)', $other, DB::table('catalogue_attribute_values as v')
            ->join('catalogue_attributes as a', 'a.id', '=', 'v.catalogue_attribute_id')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'v.catalogue_attribute_value_option_id')
            ->where('a.value_type', 'boolean')->whereNotIn('o.legacy_id', [0, 1])->count());

        $typeOfProduct = $products->mapWithKeys(fn ($p) => [(int) $p->id => (int) $p->type_id])->all();
        $featuresOfType = [];
        foreach ($typeFeatures as $tf) {
            if (in_array((int) $tf->feature_id, $booleanIds, true)) {
                $featuresOfType[(int) $tf->type_id][] = (int) $tf->feature_id;
            }
        }
        $have = [];
        foreach ($booleanLinks as $l) {
            $have[$l->product_id.'|'.$l->feature_id] = true;
        }
        $notSpecified = 0;
        $pairs = 0;
        foreach ($typeOfProduct as $productId => $typeId) {
            foreach ($featuresOfType[$typeId] ?? [] as $featureId) {
                $pairs++;
                if (! isset($have[$productId.'|'.$featureId])) {
                    $notSpecified++;
                }
            }
        }

        $ourPairs = DB::table('catalogue_products as p')
            ->join('catalogue_type_attribute as ta', 'ta.catalogue_product_type_id', '=', 'p.catalogue_product_type_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'ta.catalogue_attribute_id')
            ->whereNotNull('p.legacy_id')->where('a.value_type', 'boolean');
        $report->check('boolean: пар «товар × логічна характеристика його типу»', $pairs, (clone $ourPairs)->count());
        $report->check('boolean: Не указано — пар без жодного рядка значення', $notSpecified, (clone $ourPairs)->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('catalogue_attribute_values as v')
                ->whereColumn('v.catalogue_product_id', 'p.id')->whereColumn('v.catalogue_attribute_id', 'a.id');
        })->count());
        $report->check('boolean: обраних варіантів у словнику, окрім Да/Нет (третього стану як рядка немає)', 0, DB::table('catalogue_attribute_value_options as o')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->where('a.value_type', 'boolean')->whereNotIn('o.legacy_id', [0, 1])->count());
        $report->info("  стан: Да={$yes}, Нет={$no}, Не указано={$notSpecified} (разом пар {$pairs})");
    }

    private function checkMultiple(ReconciliationReport $report, Collection $links): void
    {
        $report->info('-- Кілька значень однієї характеристики --');

        $count = function (Collection $rows) {
            $pairs = $rows->groupBy(fn ($l) => $l->product_id.'|'.$l->feature_id)->filter(fn ($g) => $g->count() > 1);

            return [$pairs->count(), $pairs->keys()->map(fn ($k) => explode('|', $k)[0])->unique()->count(), $pairs->sum(fn ($g) => $g->count()), $pairs->max(fn ($g) => $g->count()) ?? 0];
        };

        [$pairs, $products, $rows, $max] = $count($links);
        [$pairsP, $productsP] = $count($links->filter(fn ($l) => $l->sku_id === null));

        $ours = fn (bool $productLevelOnly) => DB::table('catalogue_attribute_values as v')
            ->join('catalogue_products as p', 'p.id', '=', 'v.catalogue_product_id')
            ->when($productLevelOnly, fn ($q) => $q->whereNull('v.catalogue_product_variant_id'))
            ->groupBy('v.catalogue_product_id', 'v.catalogue_attribute_id')
            ->havingRaw('COUNT(*) > 1')
            ->selectRaw('v.catalogue_product_id as product_id, v.catalogue_attribute_id as attribute_id, COUNT(*) as n')
            ->get();

        $all = $ours(false);
        $report->check('кілька значень одної характеристики: пар (товар, характеристика)', $pairs, $all->count());
        $report->check('кілька значень одної характеристики: товарів', $products, $all->pluck('product_id')->unique()->count());
        $report->check('кілька значень одної характеристики: рядків у цих парах', $rows, (int) $all->sum('n'));
        $report->check('кілька значень одної характеристики: максимум на парі', $max, (int) ($all->max('n') ?? 0));
        $mine = $ours(true);
        $report->check('те саме, лише на рівні товару (без значень на варіантах): пар', $pairsP, $mine->count());
        $report->check('те саме, лише на рівні товару: товарів', $productsP, $mine->pluck('product_id')->unique()->count());
    }

    private function checkCorruptedColours(ReconciliationReport $report, Collection $carried, Collection $dictionary): void
    {
        $report->info('-- Зіпсовані назви кольорів (переносяться як є) --');

        $colours = $dictionary->filter(fn ($r) => ($carried[(int) $r->feature_id]->type ?? null) === 'color');
        $numeric = $colours->filter(fn ($r) => preg_match('/^[0-9]+$/', (string) $r->value) === 1);
        $blank = $colours->filter(fn ($r) => trim((string) $r->value) === '');

        $ours = fn () => DB::table('catalogue_attribute_value_options as o')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->where('a.value_type', 'color');
        $report->check('назви кольорів, що складаються лише з цифр', $numeric->count(), $ours()->whereRaw("o.value REGEXP '^[0-9]+$'")->count());
        $report->check('назви кольорів порожні', $blank->count(), $ours()->whereRaw("TRIM(o.value) = ''")->count());
        $report->info('  цифрові назви, legacy_id: '.($numeric->map(fn ($r) => $r->feature_id.'|'.$r->id)->implode(', ') ?: '-'));
        $report->info('  порожні назви, legacy_id: '.($blank->map(fn ($r) => $r->feature_id.'|'.$r->id)->implode(', ') ?: '-'));
    }

    /** Printed, not compared: those belong to earlier cards. */
    private function reportUntouched(ReconciliationReport $report): void
    {
        $report->info('-- Товари, варіанти, ціни (довідково, для порівняння до/після) --');
        $report->info('  catalogue_products: '.DB::table('catalogue_products')->count()
            .', з main_variant_id: '.DB::table('catalogue_products')->whereNotNull('main_variant_id')->count()
            .', сума deposit_amount: '.$this->num((float) DB::table('catalogue_products')->sum('deposit_amount')));
        $report->info('  catalogue_product_variants: '.DB::table('catalogue_product_variants')->count()
            .', сума price: '.$this->num((float) DB::table('catalogue_product_variants')->sum('price')));
        $report->info('  рядків без legacy_id (не наші, не порівнюються): attributes='
            .DB::table('catalogue_attributes')->whereNull('legacy_id')->count()
            .', types='.DB::table('catalogue_product_types')->whereNull('legacy_id')->count()
            .', options='.DB::table('catalogue_attribute_value_options')->whereNull('legacy_id')->count());
    }

    private function optionQuery(string $key): Builder
    {
        [$featureId, $valueId] = explode('|', $key);

        return DB::table('catalogue_attribute_value_options as o')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->where('a.legacy_id', (int) $featureId)
            ->where('o.legacy_id', (int) $valueId);
    }

    /**
     * Byte-for-byte text comparison, row by row, with `LIKE BINARY`: the
     * legacy collation is `utf8mb3_uca1400_ai_ci` and ignores diacritics and
     * case, so equal counts and lengths alone cannot see `Ñ` for `N`.
     *
     * @param  array<int|string, string|null>  $expected  key => text
     * @param  Closure(int|string): Builder  $row  query that should find exactly that row
     */
    private function checkText(ReconciliationReport $report, string $label, array $expected, Closure $row, string $column, Builder $scope): void
    {
        $legacyLength = 0;
        $mismatches = [];

        foreach ($expected as $key => $value) {
            $legacyLength += $value === null ? 0 : mb_strlen($value);

            $query = $row($key);
            $matches = $value === null
                ? $query->whereNull($column)->exists()
                : $query->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)])->exists();

            if (! $matches) {
                $mismatches[] = $key;
            }
        }

        $appLength = (int) $scope->sum(DB::raw("CHAR_LENGTH({$column})"));

        $report->check("{$label}: сума довжин", $legacyLength, $appLength);
        $report->check("{$label}: значень збігається (LIKE BINARY)", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', array_slice($mismatches, 0, 50)));
        }
    }

    /**
     * Two keyed sets compared both ways; a key present on one side only, or
     * with a different payload, is a mismatch.
     *
     * @param  array<string, mixed>  $want
     * @param  array<string, mixed>  $have
     */
    private function checkKeySets(ReconciliationReport $report, string $label, array $want, array $have): void
    {
        $missing = array_diff_key($want, $have);
        $extra = array_diff_key($have, $want);
        $different = [];
        foreach (array_intersect_key($want, $have) as $key => $value) {
            if ($value !== $have[$key]) {
                $different[] = $key;
            }
        }

        $report->check("{$label}: відсутніх у нас", 0, count($missing));
        $report->check("{$label}: зайвих у нас", 0, count($extra));
        $report->check("{$label}: з іншим вмістом", 0, count($different));
        foreach (['відсутні' => $missing, 'зайві' => $extra] as $name => $set) {
            if ($set !== []) {
                $report->info("  {$name}: ".implode(', ', array_slice(array_keys($set), 0, 30)));
            }
        }
    }

    private function num(float $value): string
    {
        return number_format($value, 6, '.', '');
    }

    private function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
