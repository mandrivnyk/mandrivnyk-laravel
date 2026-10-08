<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-149-deposit-rules.md: the deposit rule of the rental shop,
     * as settings and not as constants in code. Legacy keeps it in a template
     * (`Calculator.html`): "full OR driving licence + half OR passport + half".
     *
     * - `deposit_base` (varchar(16), no enum): which variant's price the deposit
     *   is taken from. `used` is the legacy rule (the price of the used variant,
     *   else the product's price); `new` is the mirror, offered so the base is a
     *   value and not a fact of the code.
     * - `deposit_document_percent`: the share of the full deposit still paid in
     *   money when a document is left. 50 = half, as the code and the live
     *   storefront say (confirmed by the owner, 2026-10-08).
     * - `deposit_documents`, `deposit_forms`: lists of words shown to the manager.
     *   Forms of payment are cash or a transfer; a document is not a form, it is
     *   what lowers the amount.
     *
     * The values written here are the legacy ones as the starting values. The
     * columns carry the same defaults so a row inserted without them is the rule
     * of today and not a hole; this migration reads no class of the application.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('deposit_base', 16)->default('used');
            $table->unsignedTinyInteger('deposit_document_percent')->default(50);
            $table->json('deposit_documents')->default('["Водійські права","Закордонний паспорт (біометричний)"]');
            $table->json('deposit_forms')->default('["Готівка","Переказ на рахунок"]');
        });
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn(['deposit_base', 'deposit_document_percent', 'deposit_documents', 'deposit_forms']);
        });
    }
};
