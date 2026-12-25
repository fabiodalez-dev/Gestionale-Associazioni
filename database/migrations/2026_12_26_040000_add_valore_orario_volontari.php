<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mansioni', function (Blueprint $table): void {
            $table->decimal('valore_orario', 6, 2)->nullable();
        });

        // La tariffa del giorno in cui le ore sono state registrate: se poi
        // cambia, i numeri già scritti in rendiconti e bandi restano uguali
        Schema::table('turni_assegnazioni', function (Blueprint $table): void {
            $table->decimal('valore_orario', 6, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('turni_assegnazioni', fn (Blueprint $table) => $table->dropColumn('valore_orario'));
        Schema::table('mansioni', fn (Blueprint $table) => $table->dropColumn('valore_orario'));
    }
};
