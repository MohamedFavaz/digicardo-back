<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purpose: record every renewal done in the franchise panel with the amount the customer paid.
 * Renewal money belongs fully to the franchise (no staff commission, nothing to Digicardo), so it
 * is counted in the franchise's earnings and, when a staff member renewed, in the cash that staff
 * member must hand over to the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_card_renewals', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);      // franchise owner (users.id)
            $table->char('agent_card_id', 26);     // the renewed card
            $table->char('renewed_by_id', 26);     // owner or staff member who renewed (and collected)
            $table->char('validity_plan_id', 26)->nullable();
            $table->string('plan_label')->nullable();
            $table->decimal('amount', 10, 2)->default(0); // collected from the customer
            $table->date('renewed_on');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['franchise_id', 'renewed_by_id']);
            $table->index('agent_card_id');
            $table->foreign('franchise_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('agent_card_id')->references('id')->on('agent_cards')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_card_renewals');
    }
};
