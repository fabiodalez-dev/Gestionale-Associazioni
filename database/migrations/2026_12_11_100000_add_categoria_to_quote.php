<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Categoria della quota (modalità ASD/SSD, issue #83): 'associativa' per la
 * quota sociale, l'unica che emette la tessera, attiva il socio in attesa
 * e conta per rinnovi, apertura anno, solleciti e assemblee; 'corso',
 * 'carnet' e 'centro_estivo' per le quote delle attività sportive.
 * Le quote esistenti diventano tutte associative. riferimento_* punta
 * all'iscrizione al corso o al carnet che ha generato la quota.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote', function (Blueprint $table) {
            // Valori ammessi: 'associativa' | 'corso' | 'carnet' | 'centro_estivo'
            $table->string('categoria', 20)->default('associativa')->after('tipo');
            $table->string('riferimento_type', 50)->nullable()->after('categoria');
            $table->uuid('riferimento_id')->nullable()->after('riferimento_type');

            $table->index(['associazione_id', 'categoria']);
            $table->index(['riferimento_type', 'riferimento_id']);
        });
    }

    public function down(): void
    {
        Schema::table('quote', function (Blueprint $table) {
            $table->dropIndex(['associazione_id', 'categoria']);
            $table->dropIndex(['riferimento_type', 'riferimento_id']);
            $table->dropColumn(['categoria', 'riferimento_type', 'riferimento_id']);
        });
    }
};
