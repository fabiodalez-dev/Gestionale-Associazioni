<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro delle presenze in sede (issue #49): ogni ingresso registrato dal
 * kiosk della sede, con la tessera, cercando il socio per nome oppure come
 * ospite (nome e motivo). Tabella nuova, nessun dato esistente cambia.
 *
 * socio_id, sede_id e registrata_da vanno a NULL se il record collegato viene
 * eliminato: la presenza resta nelle statistiche (giorno, ora, metodo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('presenze_sede', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('sede_id')->nullable();
            $table->uuid('socio_id')->nullable();
            $table->string('metodo', 10);
            $table->string('nome_ospite', 150)->nullable();
            $table->string('motivo', 255)->nullable();
            $table->dateTime('entrata_at');
            $table->uuid('registrata_da')->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'entrata_at']);
            $table->index(['socio_id', 'entrata_at']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('sede_id')->references('id')->on('sedi')->nullOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->nullOnDelete();
            $table->foreign('registrata_da')->references('id')->on('utenti')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('presenze_sede');
    }
};
