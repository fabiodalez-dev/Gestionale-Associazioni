<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro dei trattamenti (art. 30 GDPR) e delle violazioni (art. 33).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trattamenti_dati', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->text('finalita');
            $table->string('base_giuridica');
            $table->string('interessati');
            $table->text('dati');
            $table->text('destinatari')->nullable();
            $table->string('trasferimenti')->nullable();
            $table->string('conservazione');
            $table->text('misure')->nullable();
            $table->date('rivisto_il')->nullable();
            $table->timestamps();
        });

        Schema::create('violazioni_dati', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Non timestamp: su MySQL 5.7 il primo obbligatorio si aggiorna a ogni modifica
            $table->dateTime('scoperta_il');
            $table->text('descrizione');
            $table->unsignedInteger('interessati_numero')->nullable();
            $table->string('dati_coinvolti');
            $table->text('conseguenze')->nullable();
            $table->text('misure')->nullable();
            $table->string('rischio', 20);
            $table->text('motivazione_rischio')->nullable();
            $table->timestamp('notificata_il')->nullable();
            $table->date('interessati_avvisati_il')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('violazioni_dati');
        Schema::dropIfExists('trattamenti_dati');
    }
};
