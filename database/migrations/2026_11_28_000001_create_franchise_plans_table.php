<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * franchise_plans: which of the admin's validity plans a franchise may sell (for new cards and
     * renewals), and which one is its default. A franchise with no rows may use every active plan.
     * Rows are removed in application code when a plan or franchise is deleted (AGENTS.md rule 6).
     */
    public function up(): void
    {
        Schema::create('franchise_plans', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);
            $table->char('validity_plan_id', 26);
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->foreign('franchise_id')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('validity_plan_id')->references('id')->on('validity_plans')->onDelete('restrict');
            $table->unique(['franchise_id', 'validity_plan_id'], 'franchise_plans_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_plans');
    }
};
