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

        // E-06, docs/tasks/E-06-product-variants-etl.md, "Постачальники й
        // запас": the "наш запас" half of legacy's mixed "Склад" warehouse
        // (shop_stock.id = 2, the rows no supplier price-sync run ever
        // touched) needs a storage-role location to attach to — legacy has
        // no such entity either, same reasoning as `shop` above. No real
        // address is known for it, so `address` is left blank rather than
        // invented.
        Location::firstOrCreate(
            ['code' => 'storage'],
            [
                'name' => 'Склад',
                'role' => LocationRole::Storage,
                'address' => '',
                'is_active' => true,
            ],
        );
    }
}
