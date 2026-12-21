<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Piani rateizzati e servizi opzionali dei corsi (modalità ASD/SSD, issue
 * #83, fase 7).
 *
 * - piani_abbonamento.rate / rate_ogni_mesi: un piano a periodo può dividere
 *   la quota in più rate (vuoto o 1 = rata unica, come prima); la prima
 *   scade come oggi, le altre ogni rate_ogni_mesi mesi dall'inizio.
 * - servizi_corso: servizi a scelta di un corso o centro estivo (mensa,
 *   pre/post orario, trasporto…), con prezzo fisso o per periodo.
 * - iscrizioni_corso_servizi: i servizi scelti all'iscrizione, con nome e
 *   prezzo del momento (un cambio di listino non tocca le iscrizioni fatte).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piani_abbonamento', function (Blueprint $table) {
            $table->unsignedTinyInteger('rate')->nullable()->after('prezzo');
            $table->unsignedTinyInteger('rate_ogni_mesi')->nullable()->after('rate');
        });

        Schema::create('servizi_corso', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('corso_id');
            $table->string('nome', 150);
            $table->decimal('prezzo', 10, 2)->default(0);
            // Vero: il prezzo vale per ogni periodo dell'iscrizione (es. a settimana)
            $table->boolean('per_periodo')->default(true);
            $table->boolean('attivo')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['corso_id', 'attivo']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->cascadeOnDelete();
        });

        Schema::create('iscrizioni_corso_servizi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('iscrizione_id');
            $table->uuid('servizio_id')->nullable();
            $table->string('nome', 150);
            $table->decimal('prezzo', 10, 2)->default(0);
            $table->boolean('per_periodo')->default(true);
            $table->timestamps();

            $table->unique(['iscrizione_id', 'servizio_id']);
            $table->index('servizio_id');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('iscrizione_id')->references('id')->on('iscrizioni_corso')->cascadeOnDelete();
            $table->foreign('servizio_id')->references('id')->on('servizi_corso')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iscrizioni_corso_servizi');
        Schema::dropIfExists('servizi_corso');

        Schema::table('piani_abbonamento', function (Blueprint $table) {
            $table->dropColumn(['rate', 'rate_ogni_mesi']);
        });
    }
};
