<?php

namespace App\Modules\Suppliers\Catalogue;

use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueAttributeValueOptionTranslation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * P-688: the word a supplier wrote («Khaki», «L», «сталь») turned into an OPTION of our dictionary - the only
 * form in which `catalogue_attribute_values` can hold a value (it has no text column of its own).
 *
 * Matching is by NORMALISED text, in PHP and not in SQL: trim, the whitespace runs (the no-break space too)
 * squeezed to one, and a Unicode case fold. The database collation cannot be leaned on for this - it ignores
 * diacritics as well as case, so `=` would call «Ñ» and «N» one word - and a fold done here keeps the question
 * the same on every server. Diacritics are NOT folded: «Ñ» stays a different word, and «е» / «ё» too.
 *
 * Both the option's own `value` and any of its translations count as «the same word»: the dictionary keeps
 * Russian and Ukrainian spellings of one option side by side, and a supplier may write either.
 *
 * One more place counts, and it is the storage's own: `UNIQUE (attribute_id, value)` is compared under the
 * accent-insensitive collation, so a value the fold calls new but the key calls taken could not be inserted at
 * all. It is therefore found and reused, as an EXISTING option - the alternative is an exception.
 */
final class SupplierAttributeOption
{
    /** The width of `catalogue_attribute_value_options.value`. */
    public const MAX_LENGTH = 255;

    /** Trim, squeeze whitespace, case-fold. The empty string means «nothing to match». */
    public static function normalize(string $text): string
    {
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text;

        return mb_convert_case(trim($text), MB_CASE_FOLD, 'UTF-8');
    }

    /** The existing option this text means, or null. Writes nothing - the window uses this one. */
    public function find(CatalogueAttribute $attribute, string $text): ?CatalogueAttributeValueOption
    {
        $needle = self::normalize($text);
        if ($needle === '') {
            return null;
        }

        $options = CatalogueAttributeValueOption::query()
            ->where('catalogue_attribute_id', $attribute->id)
            ->with('translations')
            ->orderBy('sort')->orderBy('id')
            ->get();

        foreach ($options as $option) {
            if (self::normalize((string) $option->value) === $needle) {
                return $option;
            }
            foreach ($option->translations as $translation) {
                if (self::normalize((string) $translation->value) === $needle) {
                    return $option;
                }
            }
        }

        // The key's own idea of «the same», see the class note.
        return CatalogueAttributeValueOption::query()
            ->where('catalogue_attribute_id', $attribute->id)
            ->where('value', trim($text))
            ->first();
    }

    /**
     * The option for the text - the existing one, or a new one with a translation in the default language.
     * The new option's `value` is the supplier's text as it came (only the ends trimmed).
     *
     * @return array{option: CatalogueAttributeValueOption, new: bool}
     */
    public function resolve(CatalogueAttribute $attribute, string $text): array
    {
        $found = $this->find($attribute, $text);
        if ($found !== null) {
            return ['option' => $found, 'new' => false];
        }

        $value = trim($text);
        if ($value === '' || mb_strlen($value) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('A dictionary option takes 1-'.self::MAX_LENGTH.' characters.');
        }

        try {
            $option = DB::transaction(function () use ($attribute, $value): CatalogueAttributeValueOption {
                $next = CatalogueAttributeValueOption::where('catalogue_attribute_id', $attribute->id)->max('sort');
                $option = CatalogueAttributeValueOption::create([
                    'catalogue_attribute_id' => $attribute->id,
                    'value' => $value,
                    'sort' => $next === null ? 0 : (int) $next + 1,
                ]);
                CatalogueAttributeValueOptionTranslation::create([
                    'catalogue_attribute_value_option_id' => $option->id,
                    'locale' => (string) config('locales.default'),
                    'value' => $value,
                ]);

                return $option;
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody wrote the same option between the look and the insert.
            return ['option' => $this->find($attribute, $value) ?? throw new \RuntimeException('The option vanished.'), 'new' => false];
        }

        return ['option' => $option, 'new' => true];
    }
}
