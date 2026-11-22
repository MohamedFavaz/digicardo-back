<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Username redirects: when a card's username (its address) changes, the old username is kept here
 * so links, QR codes and NFC cards already handed out keep opening the card (permanent redirect).
 * A redirect row is dropped as soon as any card claims that username for itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('username_redirects', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('old_username', 30)->unique();
            $table->char('profile_id', 26);
            $table->timestamps();

            $table->foreign('profile_id')->references('id')->on('profiles')->cascadeOnDelete();
            $table->index('profile_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('username_redirects');
    }
};
