<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documenti verificabili pubblicamente con un codice breve stampato (con
 * il QR) sul PDF: ricevute delle quote e attestati di volontariato (#77).
 *
 * L'origine (ricevuta o socio) è polimorfica e SENZA chiave esterna: il
 * record sopravvive alla cancellazione della quota (che porta con sé la
 * ricevuta) e la verifica risponde "annullato" invece di "non trovato".
 * Per lo stesso motivo il contenuto verificabile è un'istantanea presa
 * all'emissione, con il solo nominativo abbreviato.
 *
 * Anche l'eliminazione dell'associazione non porta via i codici: la FK è
 * SET NULL e un documento senza associazione risulta annullato (le
 * ricevute già stampate non devono sembrare false). Prima di eliminare
 * l'associazione il controller li annulla e toglie il nominativo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documenti_verificabili', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // NULL dopo l'eliminazione dell'associazione (documento annullato)
            $table->uuid('associazione_id')->nullable();
            // 12 caratteri Crockford base32 senza trattini (mostrati come XXXX-XXXX-XXXX)
            $table->string('codice', 12)->unique();
            $table->string('tipo', 40);
            $table->string('origine_type', 100);
            $table->uuid('origine_id');
            // Istantanea del contenuto al momento dell'emissione
            $table->string('nominativo_abbreviato', 120)->nullable();
            $table->string('riferimento', 50)->nullable();
            $table->date('data_documento')->nullable();
            $table->decimal('importo', 10, 2)->nullable();
            $table->decimal('ore', 8, 2)->nullable();
            $table->dateTime('annullato_at')->nullable();
            // Un solo codice valido per documento anche con due stampe in
            // parallelo: "ricevuta:{id}" o "attestato_volontariato:{socio}:{anno}"
            // finché il codice è valido, NULL quando viene annullato (i NULL
            // non collidono nell'indice unique)
            $table->string('chiave_valida', 150)->nullable()->unique();
            $table->timestamps();

            $table->index(['origine_type', 'origine_id']);
            $table->index(['associazione_id', 'tipo']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documenti_verificabili');
    }
};
