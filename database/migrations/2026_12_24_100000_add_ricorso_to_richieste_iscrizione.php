<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ricorso contro il rifiuto di una domanda di iscrizione: chi è stato
 * rifiutato chiede che decida l'assemblea (art. 23 del Codice del Terzo
 * settore, se lo statuto non dispone diversamente).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('richieste_iscrizione', function (Blueprint $table): void {
            // Termine comunicato nell'email di rifiuto; vuoto = nessun ricorso previsto
            $table->date('ricorso_entro')->nullable();
            $table->dateTime('ricorso_chiesto_il')->nullable();
            $table->text('ricorso_motivi')->nullable();
            $table->foreignUuid('ricorso_riunione_id')->nullable()->constrained('riunioni')->nullOnDelete();
            $table->string('ricorso_esito', 20)->nullable();
            $table->date('ricorso_deciso_il')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('richieste_iscrizione', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ricorso_riunione_id');
            $table->dropColumn(['ricorso_entro', 'ricorso_chiesto_il', 'ricorso_motivi', 'ricorso_esito', 'ricorso_deciso_il']);
        });
    }
};
