<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dati di chi partecipa, uno per posto, e presa visione del regolamento alla prenotazione (#291). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prenotazione_partecipanti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('prenotazione_id')->constrained('prenotazioni')->cascadeOnDelete();
            $table->unsignedTinyInteger('posto');
            $table->string('nome', 100);
            $table->string('cognome', 100);
            $table->string('codice_fiscale', 16)->nullable();
            $table->date('data_nascita')->nullable();
            // Nome della tariffa di quel posto: dice chi va assicurato
            $table->string('tariffa', 100)->nullable();
            $table->timestamps();
        });
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->string('telefono', 30)->nullable();
            // Testo accettato, nome e impronta del PDF, giorno e ora
            $table->json('presa_visione')->nullable();
        });
        // Che cosa chiede l'evento a chi prenota; null = niente
        Schema::table('eventi', fn (Blueprint $table) => $table->json('dati_partecipanti')->nullable());
    }

    public function down(): void
    {
        Schema::table('eventi', fn (Blueprint $table) => $table->dropColumn('dati_partecipanti'));
        Schema::table('prenotazioni', fn (Blueprint $table) => $table->dropColumn(['telefono', 'presa_visione']));
        Schema::dropIfExists('prenotazione_partecipanti');
    }
};
