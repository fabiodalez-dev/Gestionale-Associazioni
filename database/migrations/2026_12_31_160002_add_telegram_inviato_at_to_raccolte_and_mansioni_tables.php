<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ultimo invio sul canale Telegram di raccolte fondi e posizioni di volontariato (#385). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raccolte_fondi', function (Blueprint $table): void {
            $table->timestamp('telegram_inviato_at')->nullable();
        });
        Schema::table('mansioni', function (Blueprint $table): void {
            $table->timestamp('telegram_inviato_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('raccolte_fondi', function (Blueprint $table): void {
            $table->dropColumn('telegram_inviato_at');
        });
        Schema::table('mansioni', function (Blueprint $table): void {
            $table->dropColumn('telegram_inviato_at');
        });
    }
};
