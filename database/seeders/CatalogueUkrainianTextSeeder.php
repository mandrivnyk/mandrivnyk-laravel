<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-652: the Ukrainian text that the characteristics block had no DATA for. The presenter
 * (`AttributesBlockPresenter`) is right - it asks uk, then ru, then the option's own base value - so a
 * Russian word on a Ukrainian page means there is no Ukrainian row to show, not a bug in the code. Measured
 * on dev 2026-12-03: 24 of 24 product types with no uk name at all, and a handful of option values that are
 * real Russian words rather than numbers or Latin brand names.
 *
 * The wordings below are the owner's, written into the card at his review of 2026-12-03 (E-06: a wording is
 * his, not ours).
 *
 * Keys are what survives a reimport, not ids: a type is keyed by its `code`, an option by its base (Russian)
 * `value`, a variant by its product's `slug` and its `article`.
 *
 * Russian rows are left in place as the fallback - nothing here deletes one.
 *
 * What it writes, and what it refuses to touch:
 *
 *  - no uk row at all           - the row is created (24 types, 16 "Да", 2 brands, variant 41);
 *  - an EMPTY uk row            - filled;
 *  - a uk row holding the RUSSIAN text itself ("оранжевый", "девочка") - overwritten: nothing was ever
 *    translated there, the text was copied;
 *  - any OTHER uk row           - left alone. That is somebody's choice, and the one "Нет" already read
 *    «немає» on dev is exactly such a choice; this seeder is not here to argue with it.
 *
 * So running it twice changes nothing the second time, and a wording typed in the admin survives it.
 */
class CatalogueUkrainianTextSeeder extends Seeder
{
    public const LOCALE = 'uk';

    /** @var array<string, string> product type `code` => the Ukrainian name */
    public const TYPE_NAMES = [
        'type-14' => 'Окуляри',
        'type-15' => 'Чохли',
        'type-17' => 'черевики для бігових лиж',
        'type-18' => 'Снігоступи',
        'type-19' => 'Бахіли',
        'type-21' => 'Пилка',
        'type-23' => 'Рюкзаки і сумки',
        'type-24' => 'Намети',
        'type-26' => 'Трекінгові палиці',
        'type-27' => 'Спальники',
        'type-28' => 'Килимки',
        'type-29' => 'Пончо',
        'type-30' => 'Пальники',
        'type-31' => 'Посуд',
        'type-32' => 'Ліхтарі',
        'type-33' => 'Шолом, каска',
        'type-34' => 'Меблі',
        'type-35' => 'Гермомішки',
        'type-36' => 'Снігоступи',
        'type-37' => 'Бігові лижі',
        'type-38' => 'Кішки',
        'type-39' => 'Захист',
        'type-40' => 'Лижні палиці',
        'type-41' => 'Гірські лижі',
    ];

    /**
     * The option's base (Russian) `value` => the Ukrainian one. Every option carrying that value gets it:
     * the dictionary is unique per `(attribute_id, value)`, so "Нет" exists once per characteristic (16 on
     * dev) and the Ukrainian word for it is the same in all of them.
     *
     * Numbers, sizes, units and Latin brand names are NOT here on purpose: "50 l", "30 cm", "S/M" and
     * "Tribe" read the same in Ukrainian, and "translating" them would only invent a difference.
     *
     * @var array<string, string>
     */
    public const OPTION_VALUES = [
        'Нет' => 'Ні',
        'Да' => 'Так',
        'оранжевый' => 'оранжевий',
        'девочка' => 'дівчинка',
        'Tribe (Украина)' => 'Tribe (Україна)',
        'Tramp Lite (Украина)' => 'Tramp Lite (Україна)',
    ];

    /** @var array<string, array{slug: string, article: string, name: string}> the variant's printed name */
    public const VARIANT_NAMES = [
        'alfa-3' => ['slug' => 'prokat-alfa3', 'article' => 'alfa-3', 'name' => 'Колір: хакі (зелений)'],
    ];

    public function run(): void
    {
        $written = self::apply();

        $this->command?->info(sprintf(
            'uk: типів %d, значень %d, варіантів %d',
            $written['types'],
            $written['values'],
            $written['variants'],
        ));
    }

    /** @return array{types: int, values: int, variants: int} how many rows were written */
    public static function apply(): array
    {
        return [
            'types' => self::applyTypes(),
            'values' => self::applyOptionValues(),
            'variants' => self::applyVariants(),
        ];
    }

    private static function applyTypes(): int
    {
        $types = DB::table('catalogue_product_types')->whereIn('code', array_keys(self::TYPE_NAMES))->pluck('id', 'code');

        $written = 0;
        foreach (self::TYPE_NAMES as $code => $name) {
            if (! isset($types[$code])) {
                continue;
            }

            $written += self::write('catalogue_product_type_translations', 'catalogue_product_type_id', (int) $types[$code], 'name', $name);
        }

        return $written;
    }

    private static function applyOptionValues(): int
    {
        $written = 0;
        foreach (self::OPTION_VALUES as $russian => $ukrainian) {
            $ids = DB::table('catalogue_attribute_value_options')->where('value', $russian)->pluck('id');

            foreach ($ids as $id) {
                $written += self::write('catalogue_attribute_value_option_translations', 'catalogue_attribute_value_option_id', (int) $id, 'value', $ukrainian);
            }
        }

        return $written;
    }

    private static function applyVariants(): int
    {
        $written = 0;
        foreach (self::VARIANT_NAMES as $variant) {
            $id = DB::table('catalogue_product_variants as v')
                ->join('catalogue_products as p', 'p.id', '=', 'v.catalogue_product_id')
                ->where('p.slug', $variant['slug'])
                ->where('v.article', $variant['article'])
                ->value('v.id');

            if ($id === null) {
                continue;
            }

            $written += self::write('catalogue_variant_translations', 'catalogue_product_variant_id', (int) $id, 'name', $variant['name']);
        }

        return $written;
    }

    /**
     * Writes the Ukrainian text of one row. Creates the uk translation when there is none, fills an empty
     * one, replaces one that still holds the Russian text, and leaves any other wording alone.
     */
    private static function write(string $table, string $key, int $id, string $column, string $value): int
    {
        $russian = DB::table($table)->where($key, $id)->where('locale', 'ru')->value($column);
        $current = DB::table($table)->where($key, $id)->where('locale', self::LOCALE)->value($column);

        if ($current === null) {
            $exists = DB::table($table)->where($key, $id)->where('locale', self::LOCALE)->exists();

            if (! $exists) {
                DB::table($table)->insert([
                    $key => $id, 'locale' => self::LOCALE, $column => $value,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return 1;
            }
        }

        $current = trim((string) $current);

        if ($current !== '' && $current !== trim((string) $russian)) {
            return 0;
        }

        if ($current === $value) {
            return 0;
        }

        return DB::table($table)->where($key, $id)->where('locale', self::LOCALE)->update([$column => $value, 'updated_at' => now()]);
    }
}
