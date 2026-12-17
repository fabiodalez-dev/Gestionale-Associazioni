<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compensi liquidati agli istruttori (modalità ASD/SSD, issue #83, fase 4):
 * ore del periodo più la percentuale sugli incassi dei corsi. Il pagamento
 * (data_pagamento) genera l'uscita in prima nota, con origine il compenso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compensi_istruttori', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('istruttore_id');
            $table->date('periodo_dal');
            $table->date('periodo_al');
            $table->decimal('ore_totali', 7, 2)->default(0);
            $table->decimal('importo_ore', 10, 2)->default(0);
            $table->decimal('base_percentuale', 10, 2)->nullable();
            $table->decimal('importo_percentuale', 10, 2)->default(0);
            $table->decimal('importo_totale', 10, 2)->default(0);
            $table->date('data_pagamento')->nullable();
            $table->string('metodo', 30)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'data_pagamento']);
            $table->index(['istruttore_id', 'periodo_al']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('istruttore_id')->references('id')->on('istruttori')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compensi_istruttori');
    }
};
