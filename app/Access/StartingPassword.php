<?php

namespace App\Access;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * P-259 (reopened 2026-10-13): what the starting password of a person may be. The ONE home of the
 * numbers 12 and 72; the form reads this class as a validation rule and CreateUser calls it, neither
 * repeats the numbers.
 *
 * The owner's word: at least 12 characters, at most 72 BYTES, no demands on composition (twelve
 * lowercase letters pass), no breach-database lookup. The units differ on purpose: the floor is in
 * characters, the ceiling in bytes, because bcrypt silently cuts a password at 72 bytes: a longer one
 * would look accepted while only its first 72 bytes worked. Laravel's `max:72` counts characters
 * (40 Ukrainian letters, 80 bytes, pass it), so the ceiling is strlen, never `max:`.
 */
final class StartingPassword implements ValidationRule
{
    public const MIN_CHARACTERS = 12;

    public const MAX_BYTES = 72;

    /** The words of the refusal, or null when the password is allowed. */
    public static function refusal(#[\SensitiveParameter] string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_CHARACTERS) {
            return 'Пароль закороткий: потрібно щонайменше '.self::MIN_CHARACTERS.' символів.';
        }
        if (strlen($password) > self::MAX_BYTES) {
            return 'Пароль задовгий: не більше '.self::MAX_BYTES.' байтів (українська літера займає два), інакше зберігся б лише його початок.';
        }

        return null;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && ($words = self::refusal($value)) !== null) {
            $fail($words);
        }
    }
}
