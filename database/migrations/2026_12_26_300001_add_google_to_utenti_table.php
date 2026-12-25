<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Account Google collegato all'utente del pannello (#210): «sub» lo identifica, l'email serve solo a mostrarlo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->string('google_sub')->nullable()->unique();
            $table->string('google_email')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->dropUnique(['google_sub']);
            $table->dropColumn(['google_sub', 'google_email']);
        });
    }
};
