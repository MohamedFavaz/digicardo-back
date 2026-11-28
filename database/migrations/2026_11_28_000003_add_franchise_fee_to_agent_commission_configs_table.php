<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * franchise_fee: a one-time amount a franchise pays the admin for the franchise. When it is set
     * the franchise is not charged per card (card_price = 0). Null = charged per card as before.
     */
    public function up(): void
    {
        Schema::table('agent_commission_configs', function (Blueprint $table) {
            $table->decimal('franchise_fee', 10, 2)->nullable()->after('card_price');
        });
    }

    public function down(): void
    {
        Schema::table('agent_commission_configs', function (Blueprint $table) {
            $table->dropColumn('franchise_fee');
        });
    }
};
