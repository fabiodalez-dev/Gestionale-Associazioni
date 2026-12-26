<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Domande presentate su carta (#260): data del foglio firmato, e scelta di conservare la scheda di chi è respinto. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('richieste_iscrizione', function (Blueprint $table): void {
            $table->date('presentata_il')->nullable();
        });
        Schema::table('candidati_seduta', function (Blueprint $table): void {
            $table->boolean('conserva_scheda')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('richieste_iscrizione', function (Blueprint $table): void {
            $table->dropColumn('presentata_il');
        });
        Schema::table('candidati_seduta', function (Blueprint $table): void {
            $table->dropColumn('conserva_scheda');
        });
    }
};
