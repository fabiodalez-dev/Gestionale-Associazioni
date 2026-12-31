<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** IBAN di chi riceve il bonifico (#407): volontari da rimborsare e fornitori da pagare. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rimborsi_spese', function (Blueprint $table): void {
            // Cifrato
            $table->text('iban')->nullable();
            $table->string('intestatario_conto', 70)->nullable();
        });
        Schema::table('fatture_ricevute', function (Blueprint $table): void {
            $table->string('iban', 34)->nullable();
            // Codice MPxx della fattura elettronica
            $table->string('modalita_pagamento', 4)->nullable();
            // Rate, acconti o un importo da pagare diverso dal totale
            $table->boolean('pagamento_diverso')->default(false);
            // Chi ha registrato il pagamento ha detto che il bonifico è andato su questo conto
            $table->boolean('iban_confermato')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('rimborsi_spese', fn (Blueprint $table) => $table->dropColumn(['iban', 'intestatario_conto']));
        Schema::table('fatture_ricevute', fn (Blueprint $table) => $table->dropColumn(['iban', 'modalita_pagamento', 'pagamento_diverso', 'iban_confermato']));
    }
};
