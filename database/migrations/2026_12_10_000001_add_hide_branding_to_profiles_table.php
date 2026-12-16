<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Made with Tapwo" switch controlled by staff (admin or franchise owner), separate from the
 * owner's own theme setting, which only counts on plans that include removing the branding.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('hide_branding')->default(false)->after('theme_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('hide_branding');
        });
    }
};
