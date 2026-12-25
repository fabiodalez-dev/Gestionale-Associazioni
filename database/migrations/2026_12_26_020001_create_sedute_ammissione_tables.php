<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ammissione dei soci in una riunione del direttivo: delibera unica con il
 * voto comune e una riga per ogni domanda, con l'esito e un voto diverso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sedute_ammissione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('riunione_id')->unique()->constrained('riunioni')->cascadeOnDelete();
            // Posto del punto nell'ordine del giorno, come nelle votazioni
            $table->unsignedSmallInteger('punto_indice')->nullable();
            $table->string('delibera_numero', 50)->nullable();
            $table->date('delibera_data')->nullable();
            $table->unsignedSmallInteger('favorevoli')->nullable();
            $table->unsignedSmallInteger('contrari')->nullable();
            $table->unsignedSmallInteger('astenuti')->nullable();
            $table->boolean('genera_tessera')->default(false);
            $table->boolean('genera_quota')->default(false);
            $table->foreignUuid('registrata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->dateTime('registrata_at')->nullable();
            $table->timestamps();
        });

        Schema::create('candidati_seduta', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('seduta_id')->constrained('sedute_ammissione')->cascadeOnDelete();
            $table->foreignUuid('richiesta_id')->constrained('richieste_iscrizione')->cascadeOnDelete();
            // Vuoto finché la delibera non è registrata
            $table->string('esito', 20)->nullable();
            // Solo fino al rifiuto, poi resta scritto sulla domanda
            $table->string('motivo')->nullable();
            $table->string('tipo_socio')->nullable();
            // Vuoti = vale il voto comune della seduta
            $table->unsignedSmallInteger('favorevoli')->nullable();
            $table->unsignedSmallInteger('contrari')->nullable();
            $table->unsignedSmallInteger('astenuti')->nullable();
            // Quando l'esito è stato applicato alla domanda
            $table->dateTime('conclusa_at')->nullable();
            $table->string('errore')->nullable();
            $table->timestamps();
            $table->unique(['seduta_id', 'richiesta_id'], 'uq_candidati_seduta');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidati_seduta');
        Schema::dropIfExists('sedute_ammissione');
    }
};
