<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dati dell'esercizio che il gestionale non calcola: servono alle soglie di legge. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rendiconti_cassa', function (Blueprint $table): void {
            $table->decimal('totale_attivo', 12, 2)->nullable();
            $table->decimal('dipendenti_medi', 6, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rendiconti_cassa', function (Blueprint $table): void {
            $table->dropColumn(['totale_attivo', 'dipendenti_medi']);
        });
    }
};
