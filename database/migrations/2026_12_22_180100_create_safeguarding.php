<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tutela dei minori e contrasto agli abusi: responsabile, documenti e segnalazioni riservate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('responsabili_safeguarding', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('utente_id')->nullable()->constrained('utenti')->nullOnDelete();
            $table->string('nome', 150);
            $table->string('email');
            $table->string('telefono', 30)->nullable();
            $table->date('nominato_il');
            $table->date('cessato_il')->nullable();
            $table->date('casellario_il')->nullable();
            $table->date('comunicato_il')->nullable();
            $table->timestamps();
        });

        Schema::create('documenti_safeguarding', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->date('adottato_il');
            $table->date('rivedere_entro')->nullable();
            $table->date('pubblicato_il')->nullable();
            $table->timestamps();
        });

        Schema::create('segnalazioni_safeguarding', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('responsabile_id')->constrained('responsabili_safeguarding')->restrictOnDelete();
            $table->string('codice', 64);
            $table->longText('testo');
            $table->text('contatto')->nullable();
            $table->string('stato', 20)->default('nuova');
            $table->longText('risposta')->nullable();
            $table->longText('note')->nullable();
            $table->timestamp('chiusa_il')->nullable();
            $table->timestamps();
            $table->unique('codice');
            $table->index(['associazione_id', 'stato']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('segnalazioni_safeguarding');
        Schema::dropIfExists('documenti_safeguarding');
        Schema::dropIfExists('responsabili_safeguarding');
    }
};
