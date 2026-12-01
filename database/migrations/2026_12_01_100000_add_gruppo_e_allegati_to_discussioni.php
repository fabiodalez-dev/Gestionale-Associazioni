<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discussioni tra soci (issue #13), seconda parte:
 * - discussioni_spazi.gruppo_dinamico_id: spazio riservato ai soci di un
 *   gruppo dinamico (accesso 'gruppo');
 * - discussioni_messaggi.allegati: percorsi delle immagini allegate al
 *   messaggio (al massimo 3, sul disco privato nella cartella del tenant).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discussioni_spazi', function (Blueprint $table) {
            $table->uuid('gruppo_dinamico_id')->nullable()->after('tag_id');

            $table->foreign('gruppo_dinamico_id')->references('id')->on('gruppi_dinamici')->nullOnDelete();
        });

        Schema::table('discussioni_messaggi', function (Blueprint $table) {
            $table->json('allegati')->nullable()->after('testo');
        });
    }

    public function down(): void
    {
        Schema::table('discussioni_messaggi', function (Blueprint $table) {
            $table->dropColumn('allegati');
        });

        Schema::table('discussioni_spazi', function (Blueprint $table) {
            $table->dropForeign(['gruppo_dinamico_id']);
            $table->dropColumn('gruppo_dinamico_id');
        });
    }
};
