<?php

namespace App\Modules\Customers\Filament;

use Closure;
use Filament\Forms\Components\TextInput;

/**
 * docs/tasks/P-175-phone-has-no-shape.md: what a typed phone must look like.
 *
 * Only the INPUT is judged. The phone is stored as typed (clients-schema, P-72)
 * and is never rewritten here; `PhoneKey` and `ClientSearch` are not touched.
 *
 * The shape: digits with the usual separators (space, brackets, dot, hyphen) and
 * an optional "+" at the very start; 9 to 15 digits. Nine is the shortest phone
 * that has a `phone_key`; fifteen is the longest an international number can be
 * (E.164). Foreign numbers are not a special case: they enter the same way, with
 * the "+" and their country code, and pass for any country. There is no
 * Ukraine-only pattern, so no foreign number is made impossible.
 *
 * A value equal to the stored one is not judged: an old record may hold fewer
 * than nine digits (P-55), and editing its client must not demand a new form.
 */
final class PhoneShape
{
    public const MIN_DIGITS = 9;

    public const MAX_DIGITS = 15;

    public const PLACEHOLDER = '+38 067 123 45 67';

    public const HINT = 'Цифри, можна з «+», пробілами, дужками й дефісами: від 9 до 15 цифр. Іноземний номер — з «+» і кодом країни.';

    /** The hint in the current language; the constant is the key. */
    public static function hint(): string
    {
        return __(self::HINT);
    }

    /** The refusal, or null when the string has the shape of a phone. */
    public static function refusal(string $value): ?string
    {
        $value = trim($value);
        $rest = str_starts_with($value, '+') ? substr($value, 1) : $value;

        if (preg_match('/[^\d\s().\-]/u', $rest, $bad) === 1) {
            return sprintf(__('У номері зайвий знак «%s»: можна цифри, пробіли, дужки, дефіс і «+» лише на початку.'), $bad[0]);
        }

        $digits = strlen(preg_replace('/\D+/', '', $value) ?? '');

        if ($digits > self::MAX_DIGITS) {
            return sprintf(__('Забагато цифр: %d, найбільше %d (довжина міжнародного номера).'), $digits, self::MAX_DIGITS);
        }

        if ($digits < self::MIN_DIGITS) {
            return sprintf(__('Замало цифр: %d, найменше %d.'), $digits, self::MIN_DIGITS);
        }

        return null;
    }

    /**
     * The one definition both order-form phone fields use.
     *
     * @param  Closure(): ?string  $stored  the phone already saved for this record, if any
     */
    public static function field(TextInput $input, ?Closure $stored = null): TextInput
    {
        return $input
            ->placeholder(self::PLACEHOLDER)
            ->extraInputAttributes(['inputmode' => 'tel'])
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($stored): void {
                $value = trim((string) $value);
                if ($value === '' || ($stored !== null && $value === trim((string) $stored()))) {
                    return;
                }
                if (($why = self::refusal($value)) !== null) {
                    $fail($why);
                }
            });
    }
}
