<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Franchise packages and franchise-owned card plans.
 *
 *  - franchise_packages            Admin catalogue: "₹25,000 for 200 card credits".
 *  - franchise_package_purchases   What each franchise bought (price and credits snapshotted). This is
 *                                  what the franchise is billed; the old one-time franchise fee is kept
 *                                  here too as an `is_fee` row so billing has a single source.
 *  - franchise_card_plans          The franchise's own plans and selling prices for its customers.
 *  - agent_cards.franchise_card_plan_id / plan_label   Which franchise plan a card was sold on.
 *  - admin_sales.franchise_payment_id   Admin revenue from a franchise is booked when money is
 *                                       RECEIVED (one admin_sales row per franchise payment).
 *
 * Data fix: the one-time fee used to be booked as admin revenue the moment it was set, paid or not.
 * Those rows are replaced by one row per payment actually received.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_packages', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('name', 100);
            $table->decimal('price', 12, 2);
            $table->unsignedInteger('card_credits');
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('franchise_package_purchases', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);
            $table->char('franchise_package_id', 26)->nullable();
            $table->string('name', 100);                 // snapshot of the package name
            $table->decimal('price', 12, 2);              // snapshot: what the franchise is billed
            $table->unsignedInteger('card_credits');      // snapshot: credits added to the quota
            $table->boolean('is_fee')->default(false);    // mirrors agent_commission_configs.franchise_fee
            $table->date('purchased_on');
            $table->string('note', 500)->nullable();
            $table->char('created_by_id', 26)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['franchise_id', 'purchased_on']);
            $table->foreign('franchise_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('franchise_package_id')->references('id')->on('franchise_packages')->nullOnDelete();
        });

        Schema::create('franchise_card_plans', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('franchise_id', 26);
            $table->string('name', 100);
            $table->decimal('price', 10, 2);
            $table->unsignedSmallInteger('months');       // how long a card on this plan stays live
            $table->string('description', 300)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['franchise_id', 'is_active']);
            $table->foreign('franchise_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('agent_cards', function (Blueprint $table) {
            $table->char('franchise_card_plan_id', 26)->nullable();
            $table->string('plan_label', 100)->nullable();
        });

        Schema::table('admin_sales', function (Blueprint $table) {
            $table->char('franchise_payment_id', 26)->nullable()->unique();
        });

        $this->moveFeesToPurchases();
        $this->bookReceivedPayments();
    }

    /** Each one-time fee becomes a purchase row (no extra credits: they are already in the quota). */
    private function moveFeesToPurchases(): void
    {
        $fees = DB::table('agent_commission_configs')
            ->join('users', 'users.id', '=', 'agent_commission_configs.agent_id')
            ->where('users.role', 'franchise')
            ->where('agent_commission_configs.franchise_fee', '>', 0)
            ->get(['users.id as franchise_id', 'users.created_at', 'agent_commission_configs.franchise_fee']);

        foreach ($fees as $row) {
            DB::table('franchise_package_purchases')->insert([
                'id' => (string) Str::ulid(),
                'franchise_id' => $row->franchise_id,
                'franchise_package_id' => null,
                'name' => 'Franchise fee',
                'price' => $row->franchise_fee,
                'card_credits' => 0,
                'is_fee' => true,
                'purchased_on' => substr((string) ($row->created_at ?? now()), 0, 10),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // These were "billed", not "received": they must not stay in admin revenue.
        DB::table('admin_sales')->where('plan_label', 'Franchise fee')->delete();
    }

    /** Payments already received from franchises become admin revenue. */
    private function bookReceivedPayments(): void
    {
        $payments = DB::table('franchise_payments')->whereNull('deleted_at')->get();
        foreach ($payments as $p) {
            DB::table('admin_sales')->insert([
                'id' => (string) Str::ulid(),
                'user_id' => $p->franchise_id,
                'validity_plan_id' => null,
                'plan_label' => 'Franchise payment',
                'amount' => $p->amount,
                'currency_symbol' => '₹',
                'sale_date' => substr((string) $p->paid_on, 0, 10),
                'franchise_payment_id' => $p->id,
                'created_at' => $p->created_at ?? now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('admin_sales')->whereNotNull('franchise_payment_id')->delete();
        Schema::table('admin_sales', function (Blueprint $table) {
            $table->dropUnique(['franchise_payment_id']);
            $table->dropColumn('franchise_payment_id');
        });
        Schema::table('agent_cards', function (Blueprint $table) {
            $table->dropColumn(['franchise_card_plan_id', 'plan_label']);
        });
        Schema::dropIfExists('franchise_card_plans');
        Schema::dropIfExists('franchise_package_purchases');
        Schema::dropIfExists('franchise_packages');
    }
};
