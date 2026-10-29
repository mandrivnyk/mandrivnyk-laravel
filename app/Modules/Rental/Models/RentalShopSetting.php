<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Pricing\WeekendRule;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-93-shop-settings.md: name, phone, working hours, sender e-mail
 * and order number format of the rental shop. One row. The price rules are
 * {@see RentalSetting}'s and are not here.
 *
 * P-108: the name is kept per locale in `rental_shop_setting_translations`
 * ({@see nameIn()}); the other four settings are one value each, on purpose.
 */
#[Fillable([
    'phone', 'sender_email', 'hours_mode', 'hours_days', 'hours_from', 'hours_to', 'order_number_format',
    'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'term_format', 'term_days_place', 'list_grid', 'term_tones', 'term_repeat', 'weekend_enabled', 'brand_mark',
])]
class RentalShopSetting extends Model
{
    public const HOURS_ALWAYS = 'always';

    public const HOURS_DAYS = 'days';

    /** P-285: the closed list of ways to write a term. The order is the order on the screen. */
    public const TERM_FULL = 'full';

    public const TERM_YEAR_ONCE = 'year_once';

    public const TERM_YEAR_ONCE_DASH = 'year_once_dash';

    public const TERM_MONTH_ONCE = 'month_once';

    public const TERM_MONTH_WORD = 'month_word';

    public const TERM_MONTH_WORD_HEAD = 'month_word_head';

    public const TERM_FORMATS = [
        self::TERM_FULL, self::TERM_YEAR_ONCE, self::TERM_YEAR_ONCE_DASH, self::TERM_MONTH_ONCE, self::TERM_MONTH_WORD, self::TERM_MONTH_WORD_HEAD,
    ];

    /** P-285: where "(9 днів)" stands next to the dates. */
    public const DAYS_UNDER = 'under';

    public const DAYS_INLINE = 'inline';

    /** P-286: which lines the lists of the admin draw. One choice for every list; the order is the order on the screen. */
    public const GRID_ROWS = 'rows';

    public const GRID_BOTH = 'both';

    public const GRID_COLS = 'cols';

    public const GRID_NONE = 'none';

    public const GRIDS = [self::GRID_ROWS, self::GRID_BOTH, self::GRID_COLS, self::GRID_NONE];

    /** P-287: whether a term that is one for every line of the group stands in each line or once, in the row of the group. */
    public const REPEAT_EACH = 'each';

    public const REPEAT_ONCE = 'once';

    /** P-548: the copy of the live site's mark (150x137), shipped in public/. */
    public const SHIPPED_BRAND_MARK = '/images/mandrivnyk-mark.png';

    /** The placeholder legacy used in the format; kept so the owner reads the same string. */
    public const ORDER_ID_PLACEHOLDER = '{$order.id}';

    /** ISO weekdays as the legacy settings stored them. */
    public const WEEKDAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Нд'];

    /** Legacy name (measured 2026-10-03): Russian, so it is the `ru` one. */
    public const DEFAULT_NAME_RU = 'Туристический прокат Mandrivnyk';

    /** P-549: the lines of the header the owner writes, in the order they stand; the key is the column of the translations table. The pickup line is not one of them: its town is PickupPlace's (P-390). */
    public const TERMS = ['terms_delivery', 'terms_payment'];

    /** P-549: the live site's words (owner's screenshots, 29.10); the Russian ones are the same sentences translated. */
    public const DEFAULT_TERMS = [
        'uk' => ['terms_delivery' => 'Доставка Новою Поштою', 'terms_payment' => 'Оплата тільки за дні прокату'],
        'ru' => ['terms_delivery' => 'Доставка Новой Почтой', 'terms_payment' => 'Оплата только за дни проката'],
    ];

    /** Legacy values (measured 2026-10-03), used when the row is missing. */
    public const DEFAULTS = [
        'phone' => 'тел. 093 662 49 36',
        'sender_email' => 'shop@mandrivnyk.kiev.ua',
        'hours_mode' => self::HOURS_DAYS,
        'hours_days' => [1, 2, 3, 4, 5],
        'hours_from' => '10:00',
        'hours_to' => '19:00',
        'order_number_format' => '#100'.self::ORDER_ID_PLACEHOLDER,
        // P-149: the deposit rule of legacy (Calculator.html); the half is confirmed by the owner, 2026-10-08.
        'deposit_document_percent' => 50,
        'deposit_documents' => ['Водійські права', 'Закордонний паспорт (біометричний)'],
        'deposit_forms' => ['Готівка', 'Переказ на рахунок'],
        // P-285: the spelling in force before the owner could choose.
        'term_format' => self::TERM_YEAR_ONCE,
        'term_days_place' => self::DAYS_UNDER,
        // P-286: the lines in force before the owner could choose.
        'list_grid' => self::GRID_ROWS,
        // P-287: what the order card did before the owner could choose: different terms painted, every line with its term.
        'term_tones' => true,
        'term_repeat' => self::REPEAT_EACH,
        // P-393: the weekend promo is on, as production runs; the constant of the rule says the same.
        'weekend_enabled' => WeekendRule::ENABLED,
        // P-548: the mark of the live site (a copy in public/images); a leading slash = shipped file, see BrandMark.
        'brand_mark' => self::SHIPPED_BRAND_MARK,
    ];

    protected function casts(): array
    {
        return ['hours_days' => 'array', 'deposit_documents' => 'array', 'deposit_forms' => 'array', 'deposit_document_percent' => 'integer', 'term_tones' => 'boolean', 'weekend_enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => app(CurrentShopSetting::class)->forget());
        static::deleted(fn () => app(CurrentShopSetting::class)->forget());
    }

    /**
     * One read per request: the order list asks for the number format on
     * every row, and the query count of the list must not grow with rows (P-60).
     */
    public static function current(): self
    {
        return app(CurrentShopSetting::class)->get();
    }

    public static function fetch(): self
    {
        $row = static::query()->orderBy('id')->first();

        if ($row === null) {
            $row = static::create(self::DEFAULTS);
            $row->translations()->create(['locale' => 'ru', 'name' => self::DEFAULT_NAME_RU] + self::DEFAULT_TERMS['ru']);
            $row->translations()->create(['locale' => 'uk', 'name' => null] + self::DEFAULT_TERMS['uk']);
        }

        return $row->load('translations');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(RentalShopSettingTranslation::class);
    }

    /**
     * The name in one locale, or null when nobody has typed it. No fallback to
     * another locale: an empty name must look empty, not like a translation.
     */
    public function nameIn(string $locale): ?string
    {
        $name = $this->translations->firstWhere('locale', $locale)?->name;

        return $name === null || $name === '' ? null : $name;
    }

    /** Sets or clears (null or blank) the name in one locale and drops the request cache. */
    public function setNameIn(string $locale, ?string $name): void
    {
        $name = $name === null ? null : trim($name);

        $this->setTranslated($locale, ['name' => $name === '' ? null : $name]);
    }

    /**
     * P-549: one line of the header's terms in one locale (`terms_delivery`, `terms_payment`), or null
     * when nobody has typed it. No fallback to another locale, as with the name: an empty line must look empty, and the
     * header then leaves no place for it.
     */
    public function termIn(string $locale, string $term): ?string
    {
        $value = $this->translations->firstWhere('locale', $locale)?->{$term};

        return $value === null || $value === '' ? null : $value;
    }

    /** Sets or clears (null or blank) one line of the terms in one locale and drops the request cache. */
    public function setTermIn(string $locale, string $term, ?string $value): void
    {
        if (! in_array($term, self::TERMS, true)) {
            throw new \InvalidArgumentException("No such line of terms: {$term}");
        }
        $value = $value === null ? null : trim($value);

        $this->setTranslated($locale, [$term => $value === '' ? null : $value]);
    }

    /** One row per locale holds the name and the terms; it goes when everything in it is empty, and not before. */
    private function setTranslated(string $locale, array $values): void
    {
        $row = $this->translations()->where('locale', $locale)->first();

        if ($row === null) {
            if (array_filter($values, fn ($v) => $v !== null) !== []) {
                $this->translations()->create(['locale' => $locale] + $values);
            }
        } else {
            $row->update($values);
            if ($row->name === null && array_filter($row->only(self::TERMS), fn ($v) => $v !== null && $v !== '') === []) {
                $row->delete();
            }
        }

        $this->unsetRelation('translations');
        app(CurrentShopSetting::class)->forget();
    }

    /** P-149: the deposit rule as a value, read from the one settings row. */
    public function depositRule(): DepositRule
    {
        return new DepositRule(
            (int) $this->deposit_document_percent,
            array_values((array) $this->deposit_documents),
            array_values((array) $this->deposit_forms),
        );
    }

    public function isAlwaysOpen(): bool
    {
        return $this->hours_mode === self::HOURS_ALWAYS;
    }
}
