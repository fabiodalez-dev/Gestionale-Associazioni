<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fatturazione a cadenza dei piani a periodo (modalità ASD/SSD, issue
 * #83): 'mensile' o 'trimestrale' generano una quota per ogni mese o
 * trimestre del corso, dal periodo in cui comincia l'iscrizione; vuota =
 * come prima, una quota (o le rate) per i periodi scelti all'iscrizione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piani_abbonamento', function (Blueprint $table) {
            // Valori ammessi: 'mensile' | 'trimestrale' | NULL
            $table->string('fatturazione', 20)->nullable()->after('rate_ogni_mesi');
        });
    }

    public function down(): void
    {
        Schema::table('piani_abbonamento', function (Blueprint $table) {
            $table->dropColumn('fatturazione');
        });
    }
};
