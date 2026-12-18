<?php

namespace App\Access;

/**
 * P-248 / ADR 0031: the closed list of powers a role may hold. Eight, confirmed by the owner
 * 2026-10-12. The list lives in code on purpose: if the meaning lived in the database, a new
 * ability would land nowhere and be silently allowed to everyone or to nobody. The database holds
 * only WHICH powers a role has (`role_powers.power`, varchar(16), no DB enum: CLAUDE.md).
 *
 * What a power unlocks is {@see PowerLayout}; a test stops the build when an ability or a screen
 * has no home there.
 */
enum Power: string
{
    case Clients = 'clients';
    case Orders = 'orders';
    case Rental = 'rental';
    case Deposits = 'deposits';
    case Fleet = 'fleet';
    case Catalogue = 'catalogue';
    case Setup = 'setup';
    case Development = 'development';

    /** The words the owner chose (ADR 0031, item 4). */
    public function label(): string
    {
        return match ($this) {
            self::Clients => 'Клієнти та їхні дані',
            self::Orders => 'Замовлення',
            self::Rental => 'Прокат',
            self::Deposits => 'Застави',
            self::Fleet => 'Парк одиниць',
            self::Catalogue => 'Каталог',
            self::Setup => 'Наладка',
            self::Development => 'Розробка',
        };
    }

    /** P-680: the same words in the language of the panel; {@see label()} stays Ukrainian (the access journal writes it into the database). */
    public function translated(): string
    {
        return __($this->label());
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
