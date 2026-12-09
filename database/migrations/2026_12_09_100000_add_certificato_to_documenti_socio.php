<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificati medici della modalità ASD/SSD (issue #83): un certificato è
 * un documento del socio di tipo "certificato_medico" con sottotipo
 * (non agonistico, agonistico, esenzione sotto i 6 anni) e data di
 * rilascio. L'indice serve all'elenco dei certificati e al promemoria
 * giornaliero, che cercano per tipo e scadenza dentro l'associazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documenti_socio', function (Blueprint $table) {
            $table->string('sottotipo', 30)->nullable()->after('tipo_documento');
            $table->date('data_rilascio')->nullable()->after('sottotipo');
            $table->index(['associazione_id', 'tipo_documento', 'data_scadenza'], 'idx_documenti_socio_tipo_scadenza');
        });
    }

    public function down(): void
    {
        Schema::table('documenti_socio', function (Blueprint $table) {
            $table->dropIndex('idx_documenti_socio_tipo_scadenza');
            $table->dropColumn(['sottotipo', 'data_rilascio']);
        });
    }
};
