<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carnet di ingressi dei soci (modalità ASD/SSD, issue #83). nome copia il
 * piano al momento dell'acquisto; ingressi_residui è il saldo dei
 * movimenti (carnet_movimenti), aggiornato sotto lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carnet', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('socio_id');
            $table->uuid('piano_id')->nullable()->index();
            $table->uuid('corso_id')->nullable()->index();
            $table->string('nome', 150);
            $table->unsignedSmallInteger('ingressi_totali');
            $table->unsignedSmallInteger('ingressi_residui');
            $table->date('data_acquisto');
            $table->date('data_scadenza')->nullable();
            // Valori ammessi: 'attivo' | 'esaurito' | 'scaduto' | 'annullato'
            $table->string('stato', 20)->default('attivo');
            $table->uuid('quota_id')->nullable()->index();
            $table->timestamps();

            $table->index(['associazione_id', 'stato']);
            $table->index(['socio_id', 'stato']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
            $table->foreign('piano_id')->references('id')->on('piani_abbonamento')->nullOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->nullOnDelete();
            $table->foreign('quota_id')->references('id')->on('quote')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carnet');
    }
};
