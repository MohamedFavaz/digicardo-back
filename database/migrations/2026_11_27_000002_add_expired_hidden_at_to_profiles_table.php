<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * profiles.expired_hidden_at: set when the scheduled job hides a card because its plan
     * (users.expires_at) ran out; cleared when the card is renewed, which makes it public again.
     * Cards hidden by hand never get this mark, so a renewal does not re-publish them.
     */
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->timestamp('expired_hidden_at')->nullable()->after('is_public');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('expired_hidden_at');
        });
    }
};
