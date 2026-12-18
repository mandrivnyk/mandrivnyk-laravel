<?php

namespace App\Modules\Rental\Filament\Support;

use App\Support\LanguageNames;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared load/save logic for the `(entity_id, locale)` translation tables
 * (ADR 0009): `catalogue_product_translations` and `catalogue_category_translations`.
 *
 * P-674 (ADR 0041): the languages are `config('locales.content')` - uk, ru, de, en - and no longer the
 * two spelled here. The trait was called `SyncsTranslations`, and the name was the smaller
 * half of the problem: the LOOPS said `['uk', 'ru']`, so a German name typed into the form would have
 * been dropped on the way to the table without a word. The table never cared: its key is
 * `(entity_id, locale)` and always was.
 *
 * A locale with no filled field is a normal state, not an omission — the
 * schema document is explicit that a missing translation must not be
 * invented from the other locale. This trait mirrors that on both sides:
 * loading a record with no `uk` row must not fabricate one for the form,
 * and saving a form where the `uk` group was left entirely blank must not
 * write an empty translation row.
 *
 * Used by both the product and category Create/Edit pages, which differ
 * only in which fields a translation carries (`extra_info` is product-only)
 * — see `translationFields()`.
 */
trait SyncsTranslations
{
    /**
     * @return array<int, string>
     */
    protected function translationFields(): array
    {
        return ['name', 'summary', 'description', 'seo_title', 'seo_description'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function extractTranslationsData(array &$data): array
    {
        $translations = $data['translations'] ?? [];
        unset($data['translations']);

        return $translations;
    }

    /**
     * @param  Model  $record
     * @return array<string, array<string, mixed>>
     */
    protected function translationsForFill($record): array
    {
        $fields = $this->translationFields();
        $byLocale = [];

        foreach (array_keys(LanguageNames::content()) as $locale) {
            $translation = $record->translations->firstWhere('locale', $locale);
            $byLocale[$locale] = $translation
                ? $translation->only($fields)
                : array_fill_keys($fields, null);
        }

        return $byLocale;
    }

    /**
     * @param  Model  $record
     * @param  array<string, array<string, mixed>>  $translations
     */
    protected function syncTranslations($record, array $translations): void
    {
        $fields = $this->translationFields();

        foreach (array_keys(LanguageNames::content()) as $locale) {
            $values = array_intersect_key($translations[$locale] ?? [], array_flip($fields));
            $hasContent = collect($values)->contains(fn ($value) => filled($value));

            if ($hasContent) {
                // forceFill, not updateOrCreate: `extra_info` is outside the
                // translation model's $fillable, and fill() would drop it
                // silently. $values is already limited to translationFields().
                $record->translations()->firstOrNew(['locale' => $locale])->forceFill($values)->save();
            } else {
                // Nothing filled in this locale's group: either there was
                // never a translation here, or the user just cleared one —
                // both must leave no row, per ADR 0009.
                $record->translations()->where('locale', $locale)->delete();
            }
        }
    }
}
