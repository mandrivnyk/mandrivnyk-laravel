<?php

namespace Database\Seeders;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use Illuminate\Database\Seeder;

/**
 * Довідкові дані, яких ETL не володіє.
 *
 * Локації не приходять із легасі: там їх немає як сутності (ADR 0012), тож
 * рядок магазину колись створили руками — і 2026-09-25 він зник разом із
 * рештою dev-бази, коли агент виконав `migrate:fresh`. Відновити його було
 * нізвідки, бо він не був відтворюваним.
 *
 * Тому все, що не приходить із легасі й не створюється людиною свідомо
 * (як обліковий запис із паролем), живе тут: `db:seed` мусить повертати
 * dev-базу в робочий стан разом із `rental:catalogue:import`.
 *
 * Ідемпотентний: `firstOrCreate` за `code`.
 */
class LocationSeeder extends Seeder
{
    public function run(): void
    {
        Location::firstOrCreate(
            ['code' => 'shop'],
            [
                'name' => 'Магазин',
                'role' => LocationRole::Customer,
                'address' => 'м.Буча',
                'is_active' => true,
            ],
        );

        // A `storage` location used to be seeded here for the "наш запас"
        // half of legacy's mixed "Склад". It is gone: E-06 no longer
        // imports own stock at all, because the numbers there turned out
        // to be placeholders (24 rows of exactly 100), not counts. A second
        // location gets created when a second real place exists.
    }
}
