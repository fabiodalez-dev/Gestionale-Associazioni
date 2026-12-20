<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Istruttori assegnati ai corsi (modalità ASD/SSD, issue #83, fase 4), con
 * tariffa e percentuale facoltative che sostituiscono quelle
 * dell'istruttore per quel corso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corso_istruttore', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id')->index();
            $table->uuid('corso_id');
            $table->uuid('istruttore_id')->index();
            $table->decimal('tariffa_oraria', 8, 2)->nullable();
            $table->decimal('percentuale', 5, 2)->nullable();
            $table->timestamps();

            $table->unique(['corso_id', 'istruttore_id']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->cascadeOnDelete();
            $table->foreign('istruttore_id')->references('id')->on('istruttori')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corso_istruttore');
    }
};
