<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-91-editable-statuses.md: the caption of an order status is data,
 * the code is not. One row per code of `OrderStatus` (seven, seeded here), the
 * owner edits the name (uk and ru), colour, icon and order. No rule reads this
 * table: strength, occupancy and the booking mapping stay in code (ADR 0010).
 *
 * The seven rows are the words the card already showed (P-60, P-84), so the
 * screens read the same after the migration as before it. Nothing is added or
 * removed through the admin: a new status is a new rule, not a caption.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_status_labels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name_uk')->nullable();
            $table->string('name_ru')->nullable();
            $table->string('color', 16)->nullable();
            $table->string('icon', 64)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $now = now();
        $rows = [
            ['request', 'Заявка', 'Заявка'],
            ['processing', 'У роботі', 'В работе'],
            ['verbal', 'Підтверджено по телефону', 'Подтверждено по телефону'],
            ['paid', 'Оплачена бронь', 'Оплаченная бронь'],
            ['issued', 'Видано', 'Выдано'],
            ['shipped', 'Відправлено', 'Отправлено'],
            ['returned', 'Здано', 'Сдано'],
        ];

        foreach ($rows as $i => [$code, $uk, $ru]) {
            DB::table('order_status_labels')->insert([
                'code' => $code, 'name_uk' => $uk, 'name_ru' => $ru, 'color' => 'gray',
                'icon' => null, 'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_labels');
    }
};
