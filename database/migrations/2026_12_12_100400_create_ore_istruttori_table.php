<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ore degli istruttori (modalità ASD/SSD, issue #83, fase 4): dalle lezioni
 * svolte (una riga per istruttore e lezione) o inserite a mano. importo è
 * calcolato alla registrazione con la tariffa del momento; compenso_id
 * segna le ore già liquidate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ore_istruttori', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('istruttore_id');
            $table->uuid('corso_id')->nullable()->index();
            $table->uuid('evento_id')->nullable()->index();
            $table->date('data');
            $table->decimal('ore', 5, 2);
            $table->decimal('tariffa_applicata', 8, 2)->nullable();
            $table->decimal('importo', 10, 2)->default(0);
            // Valori ammessi: 'lezione' | 'manuale'
            $table->string('origine', 10)->default('manuale');
            $table->uuid('compenso_id')->nullable()->index();
            $table->text('note')->nullable();
            $table->uuid('registrato_da')->nullable()->index();
            $table->timestamps();

            $table->unique(['istruttore_id', 'evento_id']);
            $table->index(['associazione_id', 'data']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('istruttore_id')->references('id')->on('istruttori')->cascadeOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->nullOnDelete();
            $table->foreign('evento_id')->references('id')->on('eventi')->nullOnDelete();
            $table->foreign('compenso_id')->references('id')->on('compensi_istruttori')->nullOnDelete();
            $table->foreign('registrato_da')->references('id')->on('utenti')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ore_istruttori');
    }
};
