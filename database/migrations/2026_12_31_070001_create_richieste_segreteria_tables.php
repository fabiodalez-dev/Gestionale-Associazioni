<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Richieste dei soci alla segreteria: argomento, stato, chi se ne occupa e i messaggi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('richieste_segreteria', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('da_tutore')->default(false);
            $table->string('richiedente', 200);
            $table->string('argomento', 30);
            $table->string('oggetto', 150);
            $table->string('stato', 20)->default('nuova');
            $table->boolean('da_rispondere')->default(true);
            $table->foreignUuid('assegnata_a')->nullable()->constrained('utenti')->nullOnDelete();
            $table->dateTime('ultimo_messaggio_il');
            $table->dateTime('chiusa_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'stato'], 'idx_richieste_segreteria_stato');
        });

        Schema::create('richieste_segreteria_messaggi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('richiesta_id')->constrained('richieste_segreteria')->cascadeOnDelete();
            $table->boolean('dalla_segreteria');
            $table->foreignUuid('utente_id')->nullable()->constrained('utenti')->nullOnDelete();
            $table->string('autore', 200);
            $table->text('testo');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('richieste_segreteria_messaggi');
        Schema::dropIfExists('richieste_segreteria');
    }
};
