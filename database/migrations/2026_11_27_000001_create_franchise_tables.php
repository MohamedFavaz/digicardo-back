<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Franchises and their staff.
     *
     * - users.role gains 'franchise' (the franchise owner, created by the admin) and
     *   'franchise_staff' (workers the owner adds).
     * - users.franchise_id: for a staff account, the franchise owner it works for.
     * - franchise_staff: the commission rule the owner set for each staff member.
     * - agent_cards gains created_by_id (who actually made the card), sale_amount (what the
     *   customer paid, optional) and staff_commission (what that staff member earns for it).
     *   A franchise's cards live in agent_cards with agent_id = the franchise owner, so the card
     *   limit, pricing and admin finance work exactly as they do for agents.
     * - franchise_staff_payments: commission the owner has paid out to each staff member.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'moderator', 'agent', 'franchise', 'franchise_staff') NOT NULL DEFAULT 'user'");
        } elseif (DB::getDriverName() === 'sqlite') {
            // SQLite stores the enum as a CHECK constraint; a plain string column accepts the new roles
            // (values are still limited by the UserRole enum cast in the application).
            Schema::table('users', function (Blueprint $table) {
                $table->string('role', 20)->default('user')->change();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->char('franchise_id', 26)->nullable()->after('agent_id');
            $table->foreign('franchise_id')->references('id')->on('users')->onDelete('restrict');
            $table->index('franchise_id', 'users_franchise_id_index');
        });

        Schema::table('agent_cards', function (Blueprint $table) {
            $table->char('created_by_id', 26)->nullable()->after('agent_id');
            $table->decimal('sale_amount', 10, 2)->nullable()->after('admin_profit');
            $table->decimal('staff_commission', 10, 2)->default(0)->after('sale_amount');
            $table->foreign('created_by_id')->references('id')->on('users')->onDelete('restrict');
            $table->index(['agent_id', 'created_by_id'], 'agent_cards_agent_id_created_by_index');
        });

        Schema::create('franchise_staff', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);
            $table->char('user_id', 26)->unique();
            $table->string('commission_type', 20)->default('fixed'); // fixed | percentage
            $table->decimal('commission_value', 10, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('franchise_id')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('restrict');
            $table->index('franchise_id', 'franchise_staff_franchise_id_index');
        });

        Schema::create('franchise_staff_payments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);
            $table->char('staff_id', 26);
            $table->decimal('amount', 10, 2);
            $table->string('method', 40)->nullable();
            $table->string('note', 255)->nullable();
            $table->date('paid_on');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('franchise_id')->references('id')->on('users')->onDelete('restrict');
            $table->foreign('staff_id')->references('id')->on('users')->onDelete('restrict');
            $table->index(['franchise_id', 'staff_id'], 'franchise_staff_payments_owner_staff_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_staff_payments');
        Schema::dropIfExists('franchise_staff');

        Schema::table('agent_cards', function (Blueprint $table) {
            $table->dropForeign(['created_by_id']);
            $table->dropIndex('agent_cards_agent_id_created_by_index');
            $table->dropColumn(['created_by_id', 'sale_amount', 'staff_commission']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['franchise_id']);
            $table->dropIndex('users_franchise_id_index');
            $table->dropColumn('franchise_id');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('user', 'admin', 'moderator', 'agent') NOT NULL DEFAULT 'user'");
        }
    }
};
