<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anonimizzazione delle presenze in sede (issue #52): dopo 365 giorni, o
 * subito quando il socio viene eliminato o cessa, la riga perde il socio e i
 * dati dell'ospite e resta solo per le statistiche (sede, data e ora, metodo).
 *
 * socio_id è già nullable con nullOnDelete (create_presenze_sede_table) e il
 * metodo (tessera / nome / ospite) distingue già soci e ospiti dopo
 * l'anonimizzazione: serve solo l'istante in cui è avvenuta. L'indice su
 * (anonimizzata_at, entrata_at) regge la passata notturna su tutti i tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('presenze_sede', function (Blueprint $table) {
            $table->dateTime('anonimizzata_at')->nullable()->after('registrata_da');
            $table->index(['anonimizzata_at', 'entrata_at']);
        });
    }

    public function down(): void
    {
        Schema::table('presenze_sede', function (Blueprint $table) {
            $table->dropIndex(['anonimizzata_at', 'entrata_at']);
            $table->dropColumn('anonimizzata_at');
        });
    }
};
