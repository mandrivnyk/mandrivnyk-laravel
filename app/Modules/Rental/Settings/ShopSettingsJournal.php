<?php

namespace App\Modules\Rental\Settings;

use App\Models\User;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use App\Support\LanguageNames;
use Illuminate\Database\Eloquent\Collection;

/**
 * P-277: writes the journal of the rental settings, one line per CHANGED setting, in the words of
 * the screen. The words are not kept here: the page hands over its fields (label and options come
 * from the form itself), so renaming a label on the screen renames it in the journal.
 *
 * What is compared is what the form shows ({@see snapshot()}), not one table row: the two names
 * live in the translations table, and a row-level diff would miss them. Both sides pass through
 * the same function, so the normalisation (days sorted, a blank name = no name) is the same.
 */
final class ShopSettingsJournal
{
    /** How many lines the screen shows; the rest is said by a number. */
    public const SHOWN = 50;

    /** The keys of the form, in the order of the screen. */
    /**
     * P-674: the per-language keys are no longer written out - `name_<locale>` and the terms follow
     * `config('locales.content')`, so opening a language opens its lines of the journal with it.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return array_merge(
            self::nameKeys(),
            self::termKeys(),
            [
                'phone', 'sender_email', 'brand_mark', 'hours_mode', 'hours_days', 'hours_from', 'hours_to',
                'order_number_format', 'deposit_document_percent', 'deposit_documents', 'deposit_forms',
                'term_format', 'term_days_place', 'term_tones', 'term_repeat', 'list_grid', 'weekend_enabled',
                'blocked_dates',
            ],
        );
    }

    /**
     * The name of the shop, one key per language: `name_uk`, `name_ru`, …
     *
     * @return list<string>
     */
    public static function nameKeys(): array
    {
        return array_map(fn (string $locale) => 'name_'.$locale, array_keys(LanguageNames::content()));
    }

    /**
     * The three labels that mean nothing alone ("З", "До", "Дні") are said under the label of the mode:
     * "Години роботи, з". Still the words of the screen, only joined.
     */
    private const UNDER_HOURS = ['hours_days', 'hours_from', 'hours_to'];

    /** @return array<string, mixed> the values the form fills, normalised for comparison */
    public static function snapshot(RentalShopSetting $row): array
    {
        $row->loadMissing('translations');
        // The name and the terms are TRANSLATIONS, not columns of the row, so they are read one by one;
        // the rest is `only()` on the row. P-674 made both lists follow `config('locales.content')`.
        $names = [];
        foreach (array_keys(LanguageNames::content()) as $locale) {
            $names['name_'.$locale] = $row->nameIn($locale);
        }

        $values = $row->only(array_diff(self::fields(), self::nameKeys(), ['blocked_dates'], self::termKeys()))
            + $names
            + ['blocked_dates' => ClosedDates::all()]
            + self::termsOf($row);

        $days = array_values(array_unique(array_map('intval', (array) $values['hours_days'])));
        sort($days);
        $values['hours_days'] = $days;
        $values['deposit_documents'] = array_values((array) $values['deposit_documents']);
        $values['deposit_forms'] = array_values((array) $values['deposit_forms']);

        $ordered = [];
        foreach (self::fields() as $key) {
            $ordered[$key] = $values[$key];
        }

        return $ordered;
    }

    /** P-549: the keys of the header's terms on the screen - `terms_delivery_uk` … - one per language (P-674). */
    public static function termKeys(): array
    {
        $keys = [];
        foreach (RentalShopSetting::TERMS as $term) {
            foreach (array_keys(LanguageNames::content()) as $locale) {
                $keys[] = "{$term}_{$locale}";
            }
        }

        return $keys;
    }

    /** @return array<string, string|null> what the form fills for the four lines */
    public static function termsOf(RentalShopSetting $row): array
    {
        $values = [];
        foreach (RentalShopSetting::TERMS as $term) {
            foreach (array_keys(LanguageNames::content()) as $locale) {
                $values["{$term}_{$locale}"] = $row->termIn($locale, $term);
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, array{label: string, options: array<array-key, string>}>  $fields  by key of the form
     * @return int how many lines were written (0 when nothing changed)
     */
    public static function record(?User $actor, array $before, array $after, array $fields): int
    {
        $now = now();
        $written = 0;

        foreach (self::fields() as $key) {
            if (! isset($fields[$key])) {
                throw new \LogicException("The settings journal has no label for «{$key}».");
            }
            if ($before[$key] === $after[$key]) {
                continue;
            }

            // P-404: closed days live in `rental_settings`, not in the row; the words are dates as on the screen.
            $note = $key === 'blocked_dates'
                ? self::named($key, $fields).': '.ClosedDatesEditor::said($before[$key]).' → '.ClosedDatesEditor::said($after[$key])
                : self::named($key, $fields).': '.self::said($before[$key], $fields[$key]['options'])
                    .' → '.self::said($after[$key], $fields[$key]['options']);

            RentalShopSettingEvent::create([
                'actor_id' => $actor?->id,
                'field' => $key,
                'occurred_at' => $now,
                'note' => $note,
            ]);
            $written++;
        }

        return $written;
    }

    /**
     * The newest lines, the actor loaded with them. Lines of one save share a moment and read in
     * the order of the screen.
     *
     * @return array{lines: Collection<int, RentalShopSettingEvent>, more: int}
     */
    public static function recent(): array
    {
        $lines = RentalShopSettingEvent::query()->with('actor')->orderByDesc('occurred_at')->orderBy('id')->limit(self::SHOWN)->get();

        return ['lines' => $lines, 'more' => $lines->count() < self::SHOWN ? 0 : max(0, RentalShopSettingEvent::query()->count() - self::SHOWN)];
    }

    /** @param  array<string, array{label: string, options: array<array-key, string>}>  $fields */
    private static function named(string $key, array $fields): string
    {
        $label = $fields[$key]['label'];

        return in_array($key, self::UNDER_HOURS, true) ? $fields['hours_mode']['label'].', '.mb_strtolower($label) : $label;
    }

    /** @param  array<array-key, string>  $options */
    private static function said(mixed $value, array $options): string
    {
        if (is_array($value)) {
            $words = array_map(fn ($v) => $options[$v] ?? (string) $v, $value);

            return $words === [] ? 'порожньо' : implode(', ', array_map(fn ($w) => "«{$w}»", $words));
        }
        if (is_bool($value)) {
            return $value ? 'увімкнено' : 'вимкнено';
        }
        if ($value === null || $value === '') {
            return 'порожньо';
        }
        if (isset($options[$value])) {
            return "«{$options[$value]}»";
        }

        return is_int($value) ? (string) $value : "«{$value}»";
    }
}
