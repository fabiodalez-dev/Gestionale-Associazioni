<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Centri estivi (#112, parte della #83): il centro con i suoi periodi (date,
 * posti, prezzo) e i servizi opzionali (prezzo per periodo scelto o una
 * tantum), le iscrizioni dei soci con i periodi e i servizi scelti.
 *
 * Ogni riga di iscrizione conserva il prezzo applicato, così cambiare il
 * listino non riscrive le iscrizioni già fatte. Il totale diventa una quota
 * (quote) collegata con quota_id.
 *
 * quote.associativa distingue la quota associativa dell'anno (rinnovo,
 * tessera, aventi diritto in assemblea) dalle quote di un servizio come il
 * centro estivo: pagarne una non emette la tessera né vale come rinnovo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote', function (Blueprint $table) {
            $table->boolean('associativa')->default(true)->after('tipo');
        });

        Schema::create('centri_estivi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->unsignedSmallInteger('anno');
            $table->text('descrizione')->nullable();
            $table->boolean('attivo')->default(true);
            $table->timestamps();

            $table->index(['associazione_id', 'anno']);
        });

        Schema::create('centri_estivi_periodi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('centro_estivo_id')->constrained('centri_estivi')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->date('data_inizio');
            $table->date('data_fine');
            $table->unsignedInteger('posti');
            $table->decimal('prezzo', 10, 2);
            $table->timestamps();

            $table->index(['centro_estivo_id', 'data_inizio']);
        });

        Schema::create('centri_estivi_servizi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('centro_estivo_id')->constrained('centri_estivi')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->string('descrizione', 255)->nullable();
            $table->decimal('prezzo', 10, 2);
            // true: il prezzo si moltiplica per i periodi scelti; false: una tantum
            $table->boolean('per_periodo')->default(true);
            $table->timestamps();

            $table->index('centro_estivo_id');
        });

        Schema::create('iscrizioni_centri_estivi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('centro_estivo_id')->constrained('centri_estivi')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('quota_id')->nullable()->unique()->constrained('quote')->nullOnDelete();
            // Valori ammessi: 'attiva' | 'annullata'
            $table->string('stato', 20)->default('attiva');
            $table->decimal('totale', 10, 2)->default(0);
            $table->text('note')->nullable();
            $table->dateTime('annullata_il')->nullable();
            $table->timestamps();

            $table->index(['centro_estivo_id', 'stato']);
            $table->index(['associazione_id', 'socio_id']);
        });

        Schema::create('iscrizioni_centri_estivi_periodi', function (Blueprint $table) {
            $table->foreignUuid('iscrizione_id')->constrained('iscrizioni_centri_estivi')->cascadeOnDelete();
            $table->foreignUuid('periodo_id')->constrained('centri_estivi_periodi')->cascadeOnDelete();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->decimal('prezzo', 10, 2);

            $table->primary(['iscrizione_id', 'periodo_id']);
            $table->index('periodo_id');
        });

        Schema::create('iscrizioni_centri_estivi_servizi', function (Blueprint $table) {
            $table->foreignUuid('iscrizione_id')->constrained('iscrizioni_centri_estivi')->cascadeOnDelete();
            $table->foreignUuid('servizio_id')->constrained('centri_estivi_servizi')->cascadeOnDelete();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Prezzo del servizio al momento della scelta e importo addebitato
            // (prezzo × periodi scelti, oppure prezzo se una tantum)
            $table->decimal('prezzo', 10, 2);
            $table->boolean('per_periodo');
            $table->decimal('importo', 10, 2);

            $table->primary(['iscrizione_id', 'servizio_id']);
            $table->index('servizio_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iscrizioni_centri_estivi_servizi');
        Schema::dropIfExists('iscrizioni_centri_estivi_periodi');
        Schema::dropIfExists('iscrizioni_centri_estivi');
        Schema::dropIfExists('centri_estivi_servizi');
        Schema::dropIfExists('centri_estivi_periodi');
        Schema::dropIfExists('centri_estivi');

        Schema::table('quote', function (Blueprint $table) {
            $table->dropColumn('associativa');
        });
    }
};
