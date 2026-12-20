<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Iscrizioni dei soci ai corsi (modalità ASD/SSD, issue #83): una per
 * corso e socio, con lista d'attesa oltre la capienza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iscrizioni_corso', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('corso_id');
            $table->uuid('socio_id')->index();
            $table->uuid('piano_id')->nullable()->index();
            // Valori ammessi: 'attiva' | 'sospesa' | 'ritirata' | 'lista_attesa'
            $table->string('stato', 20)->default('attiva');
            $table->date('data_iscrizione');
            $table->date('data_inizio')->nullable();
            $table->date('data_fine')->nullable();
            // Periodi chiesti all'iscrizione: chi va in lista d'attesa li
            // conserva per la promozione (quota e copertura)
            $table->unsignedSmallInteger('periodi')->default(1);
            $table->uuid('quota_id')->nullable()->index();
            // Scelta dell'operatore "crea la quota del piano", conservata per
            // la promozione dalla lista d'attesa
            $table->boolean('genera_quota')->default(true);
            // Quando quota o carnet del piano sono stati generati: una
            // riattivazione non li genera una seconda volta
            $table->timestamp('attivata_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['corso_id', 'socio_id']);
            $table->index(['associazione_id', 'stato']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
            $table->foreign('piano_id')->references('id')->on('piani_abbonamento')->nullOnDelete();
            $table->foreign('quota_id')->references('id')->on('quote')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iscrizioni_corso');
    }
};
