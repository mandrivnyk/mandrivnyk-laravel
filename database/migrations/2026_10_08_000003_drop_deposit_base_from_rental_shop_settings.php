<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-152-deposit-shows-what-is.md: the base of the deposit is not a
     * setting. It is the price of the used variant, the rule of legacy
     * (`shopProkatProductPolicy::depositPrice()`); P-149 offered `used`/`new` and
     * the choice is taken away.
     *
     * Only the setting goes. Nothing stored by an order is touched: the amount of
     * every line (`rental_bookings.deposit_amount`) and the terms an order copied
     * (`orders.deposit_document_percent`, `deposit_documents`, `deposit_forms`,
     * `deposit_custom_*`) are other columns and stay as they are. The column held
     * `used` in the one row that exists, which is what the code always did.
     *
     * Rolling back puts the column back with its old default, `used`.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn('deposit_base');
        });
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('deposit_base', 16)->default('used');
        });
    }
};
