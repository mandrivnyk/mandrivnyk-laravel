<?php

namespace App\Modules\Rental\Catalogue;

use App\Models\User;
use App\Modules\Rental\Filament\Support\JournalsCatalogueChanges;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueEvent;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Support\LanguageNames;
use App\Support\LocalizedName;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * P-279: writes and reads the journal of the catalogue: who changed a product or a category in the
 * admin, when, which field, from what to what. It is about an ACTION OF A PERSON, so only the
 * screens call it; the import (CatalogueImporter and the other six) never does, and nothing here
 * hangs on a model event: an observer would put one line per product into the journal on every
 * run of the import (198 products), and bury the one line the journal is for.
 *
 * The words are not kept here. The page hands over its fields ({@see JournalsCatalogueChanges}),
 * the label and the options come from the form itself, so renaming a label on the screen renames
 * it in the journal. What is compared is what the form shows ({@see productSnapshot()}), not one
 * table row: translations, tariff and tiers live in other tables.
 *
 * One line per CHANGED field; a save that changes nothing writes nothing. Images, variants and
 * the links to extra categories are not here: they have their own blocks and mass actions.
 */
final class CatalogueJournal
{
    /** How many lines a window shows; the rest is said by a number. */
    public const SHOWN = 50;

    private const PRODUCT_TEXTS = ['name', 'summary', 'description', 'kit', 'extra_info', 'seo_title', 'seo_description'];

    private const CATEGORY_TEXTS = ['name', 'summary', 'description', 'seo_title', 'seo_description', 'seo_keywords'];

    private const TARIFF_COLUMNS = ['currency', 'price_next', 'tier_count', 'weekend_mode'];

    /** Fields whose value is a number: `250.00` and `250` are the same value. */
    private const NUMBERS = ['min_rental_days', 'fleet_capacity', 'servicing_days', 'deposit_amount', 'tariff.price_next', 'tariff.tier_count'];

    private const BOOLEANS = ['is_rentable', 'is_published', 'tracks_units', 'is_active'];

    /**
     * @param  list<string>  $columns  the columns of `catalogue_products` the form saves: asked of the form
     *                                 ({@see JournalsCatalogueChanges::journalColumns()}),
     *                                 so a field added to the form is in the journal without a second list
     * @return array<string, mixed> the values the product form fills, normalised for comparison
     */
    public static function productSnapshot(int|CatalogueProduct $product, array $columns): array
    {
        $row = CatalogueProduct::query()->with(['translations', 'tariff.tiers'])->findOrFail($product instanceof CatalogueProduct ? $product->id : $product);
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = self::value($column, $row->getAttribute($column));
        }
        $out += self::texts($row, self::PRODUCT_TEXTS);
        foreach (self::TARIFF_COLUMNS as $column) {
            $value = $row->tariff?->getAttribute($column);
            $out['tariff.'.$column] = self::value('tariff.'.$column, $value instanceof \BackedEnum ? $value->value : $value);
        }
        foreach ($row->tariff?->tiers->sortBy('day') ?? [] as $tier) {
            $out['tariff_tiers.'.$tier->day] = self::number($tier->price);
        }

        return $out;
    }

    /**
     * @param  list<string>  $columns  as for {@see productSnapshot()}
     * @return array<string, mixed>
     */
    public static function categorySnapshot(int|CatalogueCategory $category, array $columns): array
    {
        $row = CatalogueCategory::query()->with('translations')->findOrFail($category instanceof CatalogueCategory ? $category->id : $category);
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = self::value($column, $row->getAttribute($column));
        }

        return $out + self::texts($row, self::CATEGORY_TEXTS);
    }

    /**
     * One line per changed field. `$fields` is by key of the form: the label, and the options when
     * the field is a choice. A changed key the form has no label for is a drift between the journal
     * and the screen and stops the save (the tiers are the exception, see {@see label()}).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, array{label: string, options: array<array-key, string>}>  $fields
     * @return int how many lines were written (0 when nothing changed)
     */
    public static function record(?User $actor, string $subject, int $id, string $title, array $before, array $after, array $fields): int
    {
        $now = now();
        $written = 0;

        foreach (array_keys($before + $after) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($old === $new) {
                continue;
            }
            $options = $fields[$key]['options'] ?? [];

            CatalogueEvent::create([
                'subject' => $subject,
                'subject_id' => $id,
                'subject_label' => $title,
                'type' => CatalogueEvent::UPDATED,
                'actor_id' => $actor?->id,
                'field' => $key,
                'label' => self::label($key, $fields),
                'old_value' => self::said($old, $options),
                'new_value' => self::said($new, $options),
                'occurred_at' => $now,
            ]);
            $written++;
        }

        return $written;
    }

    public static function created(?User $actor, string $subject, int $id, string $title): void
    {
        self::mark($actor, $subject, $id, $title, CatalogueEvent::CREATED);
    }

    public static function deleted(?User $actor, string $subject, int $id, string $title): void
    {
        self::mark($actor, $subject, $id, $title, CatalogueEvent::DELETED);
    }

    public static function productTitle(CatalogueProduct $product): string
    {
        $product->loadMissing('translations');

        return LocalizedName::of($product->translations) ?? $product->slug;
    }

    /**
     * The newest lines about one product or category, the actor loaded with them.
     *
     * @return array{lines: Collection<int, CatalogueEvent>, more: int, withSubject: bool}
     */
    public static function about(string $subject, int $id): array
    {
        return self::read(CatalogueEvent::query()->where('subject', $subject)->where('subject_id', $id), false);
    }

    /** @return array{lines: Collection<int, CatalogueEvent>, more: int, withSubject: bool} the newest lines of all products or all categories */
    public static function recent(string $subject): array
    {
        return self::read(CatalogueEvent::query()->where('subject', $subject), true);
    }

    /** @return array{lines: Collection<int, CatalogueEvent>, more: int, withSubject: bool} */
    private static function read($query, bool $withSubject): array
    {
        $lines = (clone $query)->with('actor')->orderByDesc('occurred_at')->orderBy('id')->limit(self::SHOWN)->get();

        return [
            'lines' => $lines,
            'more' => $lines->count() < self::SHOWN ? 0 : max(0, $query->count() - self::SHOWN),
            'withSubject' => $withSubject,
        ];
    }

    private static function mark(?User $actor, string $subject, int $id, string $title, string $type): void
    {
        CatalogueEvent::create([
            'subject' => $subject,
            'subject_id' => $id,
            'subject_label' => $title,
            'type' => $type,
            'actor_id' => $actor?->id,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed> `translations.{locale}.{field}`, blank = no value
     */
    private static function texts($row, array $fields): array
    {
        $out = [];
        // P-674: every language the content is kept in, not the two this line used to name - otherwise a
        // German name typed into the form would change nothing visible in the journal, and a field the
        // journal does not compare is a field whose change nobody can see afterwards.
        foreach (array_keys(LanguageNames::content()) as $locale) {
            $translation = $row->translations->firstWhere('locale', $locale);
            foreach ($fields as $field) {
                $value = $translation?->getAttribute($field);
                $out["translations.{$locale}.{$field}"] = $value === null || $value === '' ? null : (string) $value;
            }
        }

        return $out;
    }

    private static function value(string $key, mixed $value): mixed
    {
        if (in_array($key, self::BOOLEANS, true)) {
            return (bool) $value;
        }
        if (in_array($key, self::NUMBERS, true)) {
            return self::number($value);
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    private static function number(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    /** @param  array<array-key, string>  $options */
    private static function said(mixed $value, array $options): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'так' : 'ні';
        }

        return $options[$value] ?? (string) $value;
    }

    /**
     * The label of the form. A day of the tariff that the form no longer renders (the tier count was
     * lowered, so the day is gone) has no field to ask: it is said in the words of a sibling day
     * when one is on the screen, else "Сходинки тарифу, день N".
     *
     * @param  array<string, array{label: string, options: array<array-key, string>}>  $fields
     */
    private static function label(string $key, array $fields): string
    {
        if (isset($fields[$key])) {
            return $fields[$key]['label'];
        }
        if (str_starts_with($key, 'tariff_tiers.')) {
            $day = substr($key, strlen('tariff_tiers.'));
            foreach ($fields as $other => $field) {
                if (str_starts_with($other, 'tariff_tiers.')) {
                    return preg_replace('/\d+$/u', $day, $field['label']);
                }
            }

            return 'Сходинки тарифу, день '.$day;
        }

        throw new LogicException("The catalogue journal has no label for «{$key}».");
    }
}
