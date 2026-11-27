<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * franchise_cash_handovers: money a staff member hands to the franchise owner (what they
     * collected from customers minus their commission). Staff record it as "pending"; the owner
     * confirms (or rejects) it. Owner-recorded handovers are confirmed straight away.
     */
    public function up(): void
    {
        Schema::create('franchise_cash_handovers', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);
            $table->char('staff_id', 26);
            $table->decimal('amount', 10, 2);
            $table->string('method', 40)->nullable();
            $table->string('note', 255)->nullable();
            $table->date('handed_on');
            $table->string('status', 20)->default('pending'); // pending | confirmed | rejected
            $table->string('reject_reason', 255)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('franchise_id')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('staff_id')->references('id')->on('users')->onDelete('restrict');
            $table->index(['franchise_id', 'status'], 'franchise_cash_handovers_owner_status_index');
            $table->index(['franchise_id', 'staff_id'], 'franchise_cash_handovers_owner_staff_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_cash_handovers');
    }
};
