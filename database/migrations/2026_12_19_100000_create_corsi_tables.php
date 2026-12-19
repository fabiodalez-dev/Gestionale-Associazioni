<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corsi sportivi con piani tariffari (#111, parte della #83): il corso
 * (disciplina, stagione, periodo, istruttore, serie di eventi delle lezioni,
 * posti), i suoi piani tariffari (mensile, trimestrale, stagionale o
 * rateizzato) e le iscrizioni dei soci.
 *
 * Le quote generate dall'iscrizione sono quote normali (pagamento, ricevuta,
 * prima nota, estratto conto) con quote.corso_iscrizione_id valorizzato: è
 * quello che le distingue dalla quota associativa dell'anno nei rinnovi,
 * nell'apertura dell'anno e nell'emissione delle tessere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corsi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->string('disciplina', 150);
            $table->string('stagione', 20);
            $table->date('data_inizio');
            $table->date('data_fine');
            $table->foreignUuid('istruttore_id')->nullable()->constrained('istruttori')->nullOnDelete();
            // Serie di eventi ricorrenti delle lezioni (eventi.serie_id): niente
            // chiave esterna, la serie non ha una tabella propria
            $table->uuid('serie_id')->nullable();
            $table->unsignedInteger('posti_massimi')->nullable();
            $table->text('descrizione')->nullable();
            $table->boolean('attivo')->default(true);
            $table->timestamps();

            $table->index(['associazione_id', 'attivo']);
            $table->index(['associazione_id', 'stagione']);
        });

        Schema::create('corsi_piani', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('corso_id')->constrained('corsi')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->string('nome', 100)->nullable();
            // Importo di ogni periodo (mese, trimestre, stagione); null per il rateizzato
            $table->decimal('importo', 10, 2)->nullable();
            // Rateizzato: [{importo, scadenza}, …] in ordine di scadenza
            $table->json('rate')->nullable();
            $table->boolean('attivo')->default(true);
            $table->timestamps();
        });

        Schema::create('corsi_iscrizioni', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('corso_id')->constrained('corsi')->cascadeOnDelete();
            $table->foreignUuid('piano_id')->constrained('corsi_piani')->restrictOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->date('data_iscrizione');
            $table->date('data_ritiro')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['corso_id', 'data_ritiro']);
            $table->index(['socio_id', 'data_ritiro']);
        });

        Schema::table('quote', function (Blueprint $table) {
            $table->foreignUuid('corso_iscrizione_id')->nullable()->after('tipo')->constrained('corsi_iscrizioni')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quote', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corso_iscrizione_id');
        });

        Schema::dropIfExists('corsi_iscrizioni');
        Schema::dropIfExists('corsi_piani');
        Schema::dropIfExists('corsi');
    }
};
