<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purpose: money a franchise pays the admin (its one-time fee, or its per-card charges), recorded
 * by the admin. Billed − received = what the franchise still owes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_payments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);          // franchise owner (users.id)
            $table->decimal('amount', 12, 2);
            $table->string('method', 40)->nullable();  // cash, UPI, bank transfer…
            $table->string('reference', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->date('paid_on');
            $table->char('recorded_by_id', 26)->nullable(); // admin who recorded it
            $table->timestamps();
            $table->softDeletes();

            $table->index(['franchise_id', 'paid_on']);
            $table->foreign('franchise_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_payments');
    }
};
