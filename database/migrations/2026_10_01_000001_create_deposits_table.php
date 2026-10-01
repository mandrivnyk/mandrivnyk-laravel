<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Застава: життєвий цикл, а не сума"
     * and "Повернення застави переказом" (ADR 0015).
     *
     * `order_id` has no FK constraint, exactly like `rental_bookings.order_id`:
     * the Orders module's table does not exist yet.
     *
     * Money is decimal(15,2) ("Точність грошових колонок": DepositResolver
     * rounds to 2). All four amounts are nullable: a document deposit has no
     * amount at all, and held/returned/withheld stay empty until that event
     * happens. `kind` is varchar(16); `status` is varchar(32), NOT 16:
     * the document's own value `partially_returned` is 18 characters, so the
     * CLAUDE.md convention (P-35) does not fit it. Both are plain strings with PHP enum casts
     * (DepositKind, DepositStatus), no DB enum (CLAUDE.md, P-35).
     *
     * The document stores only its kind (`document_kind`), never a number.
     * The card is stored only as mask, token and provider operation id,
     * never the full number (ADR 0015, point 8). No `legacy_id`: legacy has
     * no deposit as a fact (docs/migration/07-order-model.md).
     */
    public function up(): void
    {
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('kind', 16);
            $table->string('status', 32);
            $table->decimal('expected_amount', 15, 2)->nullable();
            $table->decimal('held_amount', 15, 2)->nullable();
            $table->timestamp('held_at')->nullable();
            $table->foreignId('held_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('returned_amount', 15, 2)->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('withheld_amount', 15, 2)->nullable();
            $table->text('withheld_reason')->nullable();
            $table->foreignId('withheld_fleet_unit_id')->nullable()->constrained('fleet_units');
            $table->string('document_kind', 64)->nullable();
            $table->string('card_mask', 32)->nullable();
            $table->string('card_token')->nullable();
            $table->string('provider_operation_id')->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposits');
    }
};
