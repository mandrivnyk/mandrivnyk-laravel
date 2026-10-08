<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-149-deposit-rules.md: an order carries its own deposit terms.
     *
     * The rule lives in `rental_shop_settings` and changes. An order must not
     * change with it, so at creation the order copies what it needs:
     * the share paid in money when a document is left, the accepted documents
     * and the forms of payment. The full amount is not here: it is the sum of
     * the lines' `rental_bookings.deposit_amount`, written the same moment.
     *
     * All five columns are NULL for history: an imported order, or one made
     * before this card, has no recorded terms, and NULL says exactly that. It is
     * never filled in afterwards from today's rule (rental-schema.md, P-58).
     *
     * The individual deposit is a figure and a text typed by a person:
     * `deposit_custom_amount` and `deposit_custom_note` are set together or not
     * at all. Not the lifecycle of a deposit (ADR 0015): `deposits` is untouched.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('deposit_document_percent')->nullable();
            $table->json('deposit_documents')->nullable();
            $table->json('deposit_forms')->nullable();
            $table->decimal('deposit_custom_amount', 15, 2)->nullable();
            $table->text('deposit_custom_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'deposit_document_percent', 'deposit_documents', 'deposit_forms',
                'deposit_custom_amount', 'deposit_custom_note',
            ]);
        });
    }
};
