<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allegati dell'iscrizione di un ospite in attesa di conferma (modalità
 * ASD/SSD, issue #83, fase 5): firma e certificato medico restano su disco
 * privato in iscrizioni-in-sospeso/{associazione}/{id} e qui ci sono solo
 * percorsi e dati di contorno (firmatario, IP, scadenza del certificato).
 * Testo cifrato con la APP_KEY come dati_form (cast encrypted:array), non
 * una colonna json: il JSON cifrato non sarebbe JSON valido per MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iscrizioni_da_confermare', function (Blueprint $table) {
            $table->text('allegati')->nullable()->after('dati_form');
        });
    }

    public function down(): void
    {
        Schema::table('iscrizioni_da_confermare', function (Blueprint $table) {
            $table->dropColumn('allegati');
        });
    }
};
