<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Esercizi chiusi: i movimenti del periodo non cambiano più. Una riga per
 * ogni chiusura; con la riapertura la riga resta come storico.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('esercizi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->date('dal');
            $table->date('al');
            $table->dateTime('chiuso_il');
            $table->foreignUuid('chiuso_da')->nullable()->constrained('utenti')->nullOnDelete();
            // Assemblea che ha approvato il rendiconto
            $table->foreignUuid('riunione_id')->nullable()->constrained('riunioni')->nullOnDelete();
            // Importi del rendiconto al momento della chiusura
            $table->json('rendiconto');
            $table->dateTime('riaperto_il')->nullable();
            $table->foreignUuid('riaperto_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->text('motivo_riapertura')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'dal', 'al']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esercizi');
    }
};
