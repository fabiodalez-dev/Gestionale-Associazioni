<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Movimenti che si ripetono e proposte da registrare in prima nota. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movimenti_ricorrenti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->nullOnDelete();
            $table->string('tipo', 20);
            $table->string('descrizione', 200);
            $table->decimal('importo', 10, 2);
            $table->foreignUuid('categoria_id')->nullable()->constrained('categorie_movimento')->nullOnDelete();
            $table->string('natura', 15)->nullable();
            $table->foreignUuid('progetto_id')->nullable()->constrained('progetti')->nullOnDelete();
            $table->string('metodo', 50)->nullable();
            $table->foreignUuid('conto_id')->nullable()->constrained('conti')->nullOnDelete();
            $table->unsignedTinyInteger('ogni_mesi');
            // Il giorno voluto: nei mesi più corti vale l'ultimo, ma questo non cambia
            $table->unsignedTinyInteger('giorno');
            $table->date('prossima');
            $table->date('fino_al')->nullable();
            $table->boolean('attivo')->default(true);
            $table->boolean('automatico')->default(false);
            $table->timestamps();

            $table->index(['attivo', 'prossima'], 'idx_mov_ricorrenti_prossima');
        });

        Schema::create('proposte_movimento', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('ricorrente_id')->constrained('movimenti_ricorrenti')->cascadeOnDelete();
            $table->date('data');
            $table->string('stato', 20)->default('da_registrare');
            $table->foreignUuid('movimento_id')->nullable()->constrained('movimenti')->nullOnDelete();
            $table->timestamps();

            $table->unique(['ricorrente_id', 'data'], 'uq_proposte_movimento_data');
            $table->index(['associazione_id', 'stato', 'data'], 'idx_proposte_movimento_stato');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposte_movimento');
        Schema::dropIfExists('movimenti_ricorrenti');
    }
};
