<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bandi e contributi, con le spese di prima nota da rendicontare.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bandi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('titolo', 200);
            $table->string('ente', 150);
            $table->string('url', 500)->nullable();
            $table->string('stato', 20)->default('da_valutare');
            $table->date('scade_il')->nullable();
            $table->decimal('importo_richiesto', 12, 2)->nullable();
            $table->decimal('importo_assegnato', 12, 2)->nullable();
            $table->date('spese_dal')->nullable();
            $table->date('spese_al')->nullable();
            $table->date('rendiconto_entro')->nullable();
            $table->date('rendicontato_il')->nullable();
            $table->foreignUuid('progetto_id')->nullable()->constrained('progetti')->nullOnDelete();
            $table->json('voci')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('spese_bando', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('bando_id')->constrained('bandi')->cascadeOnDelete();
            $table->foreignUuid('movimento_id')->constrained('movimenti')->cascadeOnDelete();
            $table->string('voce', 100);
            $table->decimal('importo', 12, 2);
            $table->timestamps();
            $table->index(['bando_id', 'voce']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spese_bando');
        Schema::dropIfExists('bandi');
    }
};
