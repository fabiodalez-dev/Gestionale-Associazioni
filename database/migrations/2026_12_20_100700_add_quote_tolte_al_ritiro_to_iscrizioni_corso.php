<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quote tolte al ritiro da un corso (modalità ASD/SSD, issue #83): elenco
 * JSON di {tipo, importo, data_scadenza} delle quote non pagate eliminate,
 * che una riattivazione addebita di nuovo una volta sola (poi torna vuoto).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iscrizioni_corso', function (Blueprint $table) {
            $table->json('quote_tolte_al_ritiro')->nullable()->after('attivata_at');
        });
    }

    public function down(): void
    {
        Schema::table('iscrizioni_corso', function (Blueprint $table) {
            $table->dropColumn('quote_tolte_al_ritiro');
        });
    }
};
