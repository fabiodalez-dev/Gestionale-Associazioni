<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Periodi datati dei centri estivi (modalità ASD/SSD, issue #83): le
 * settimane (o i turni) di un centro estivo, anche non contigue, ognuna
 * con le sue date, il prezzo e i posti (vuoti = illimitati).
 *
 * - periodi_corso: il listino dei periodi del corso;
 * - iscrizioni_corso_periodi: i periodi scelti all'iscrizione, con nome,
 *   date e prezzo del momento (un cambio di listino non tocca le
 *   iscrizioni fatte). periodo_id resta vuoto se il periodo viene
 *   eliminato; la riga resta come storico.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('periodi_corso', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('corso_id');
            $table->string('nome', 150);
            $table->date('data_inizio');
            $table->date('data_fine');
            $table->decimal('prezzo', 10, 2)->default(0);
            // Vuoto = posti illimitati
            $table->unsignedSmallInteger('posti')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['corso_id', 'data_inizio']);
            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->cascadeOnDelete();
        });

        Schema::create('iscrizioni_corso_periodi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('iscrizione_id');
            $table->uuid('periodo_id')->nullable();
            $table->string('nome', 150);
            $table->date('data_inizio');
            $table->date('data_fine');
            $table->decimal('prezzo', 10, 2)->default(0);
            $table->timestamps();

            $table->unique(['iscrizione_id', 'periodo_id']);
            $table->index('periodo_id');
            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('iscrizione_id')->references('id')->on('iscrizioni_corso')->cascadeOnDelete();
            $table->foreign('periodo_id')->references('id')->on('periodi_corso')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iscrizioni_corso_periodi');
        Schema::dropIfExists('periodi_corso');
    }
};
