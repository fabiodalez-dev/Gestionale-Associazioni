<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verifica dei documenti del socio (modalità ASD/SSD, issue #83, fase 5):
 * un certificato medico caricato dal modulo pubblico nasce "da verificare"
 * (verificato_at null) e vale per il controllo al check-in solo dopo che
 * la segreteria lo ha verificato.
 *
 * I documenti già presenti sono stati caricati dalla segreteria: prendono
 * verificato_at = created_at, così per loro non cambia nulla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documenti_socio', function (Blueprint $table) {
            $table->dateTime('verificato_at')->nullable()->after('caricato_da');
            $table->uuid('verificato_da')->nullable()->after('verificato_at')->index();

            $table->foreign('verificato_da')->references('id')->on('utenti')->nullOnDelete();
        });

        DB::table('documenti_socio')
            ->whereNull('verificato_at')
            ->update(['verificato_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('documenti_socio', function (Blueprint $table) {
            $table->dropForeign(['verificato_da']);
            $table->dropIndex(['verificato_da']);
            $table->dropColumn(['verificato_at', 'verificato_da']);
        });
    }
};
