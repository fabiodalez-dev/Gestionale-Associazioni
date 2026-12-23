<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documenti da firmare con un codice ricevuto via email o SMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('richieste_firma', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('titolo', 200);
            $table->text('testo')->nullable();
            $table->string('impronta', 64);
            $table->date('scade_il');
            $table->foreignUuid('creata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('firme_documento', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('richiesta_id')->constrained('richieste_firma')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('canale', 10)->nullable();
            $table->string('codice')->nullable();
            $table->timestamp('codice_scade_il')->nullable();
            $table->unsignedSmallInteger('tentativi')->default(0);
            $table->unsignedSmallInteger('codici_oggi')->default(0);
            $table->date('codici_il')->nullable();
            $table->string('firmatario', 150)->nullable();
            $table->string('in_qualita_di', 20)->nullable();
            $table->timestamp('firmato_il')->nullable();
            $table->timestamp('rifiutato_il')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
            $table->unique(['richiesta_id', 'socio_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('firme_documento');
        Schema::dropIfExists('richieste_firma');
    }
};
