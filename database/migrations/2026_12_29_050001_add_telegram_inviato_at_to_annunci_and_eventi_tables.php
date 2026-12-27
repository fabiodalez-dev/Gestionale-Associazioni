<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ultimo invio sul canale Telegram dell'associazione (#288). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('annunci', function (Blueprint $table): void {
            $table->timestamp('telegram_inviato_at')->nullable();
        });
        Schema::table('eventi', function (Blueprint $table): void {
            $table->timestamp('telegram_inviato_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('annunci', function (Blueprint $table): void {
            $table->dropColumn('telegram_inviato_at');
        });
        Schema::table('eventi', function (Blueprint $table): void {
            $table->dropColumn('telegram_inviato_at');
        });
    }
};
