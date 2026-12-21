<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nota per la detrazione delle spese sportive in attesa di un codice fiscale
 * (modalità ASD/SSD, issue #83): se all'emissione manca un codice fiscale
 * richiesto dal testo, la nota non si stampa con il dato vuoto ma resta qui,
 * già composta tranne i codici fiscali mancanti. Si completa al primo PDF
 * con i dati presenti e da lì entra nella nota fiscale della ricevuta.
 * Vuota nelle ricevute esistenti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->text('detrazione_in_attesa')->nullable()->after('nota_fiscale');
        });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->dropColumn('detrazione_in_attesa');
        });
    }
};
