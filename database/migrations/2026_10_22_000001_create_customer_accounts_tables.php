<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-423 / ADR 0036: the buyer's account on the storefront.
 *
 * Not `users` (the staff: role, panel settings) and not `clients` (the manager's reference book of 1948 rows,
 * none of which registered itself). The account POINTS at clients, through `customer_account_client`, and one
 * account may hold SEVERAL client rows: CreateOrder::newClient() makes a new row for every order from the
 * site, so a person with three orders stands as three rows (4 rows with several orders, 166 phone numbers
 * with several, measured 2026-10-21). `client_id` is unique, so a client row has at most one owner: the link
 * is one-to-many, account to clients. It starts empty; filling it is the claim card (P-426), not this one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('customer_account_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('customer_account_client', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained('customer_accounts')->cascadeOnDelete();
            $table->foreignId('client_id')->unique()->constrained('clients')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_account_client');
        Schema::dropIfExists('customer_account_password_reset_tokens');
        Schema::dropIfExists('customer_accounts');
    }
};
