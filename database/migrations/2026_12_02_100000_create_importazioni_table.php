<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storico degli import da file (#55): chi ha importato cosa, quando, con
 * quali conteggi e quanto è durato, più gli errori riga per riga con la
 * colonna, il motivo, il valore e la riga grezza del file, così le righe
 * scartate si possono scaricare, correggere e reimportare.
 *
 * I record contengono dati personali (le righe grezze): vengono cancellati
 * dopo 12 mesi con model:prune (Importazione::prunable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('importazioni', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('utente_id')->nullable();
            $table->string('tipo', 30);
            $table->string('nome_file');
            $table->json('intestazioni')->nullable();
            $table->unsignedInteger('righe_lette')->default(0);
            $table->unsignedInteger('create')->default(0);
            $table->unsignedInteger('aggiornate')->default(0);
            $table->unsignedInteger('scartate')->default(0);
            $table->unsignedInteger('invariate')->default(0);
            $table->unsignedInteger('non_trovate')->default(0);
            $table->unsignedInteger('durata_ms')->default(0);
            $table->timestamps();

            $table->index(['associazione_id', 'created_at']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('utente_id')->references('id')->on('utenti')->nullOnDelete();
        });

        Schema::create('importazioni_errori', function (Blueprint $table) {
            $table->id();
            $table->uuid('importazione_id');
            $table->unsignedInteger('riga');
            $table->string('colonna', 100)->nullable();
            $table->text('motivo');
            $table->text('valore')->nullable();
            $table->json('dati')->nullable();

            $table->index(['importazione_id', 'riga']);

            $table->foreign('importazione_id')->references('id')->on('importazioni')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('importazioni_errori');
        Schema::dropIfExists('importazioni');
    }
};
