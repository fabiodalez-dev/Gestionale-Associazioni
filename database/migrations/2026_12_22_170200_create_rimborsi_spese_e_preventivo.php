<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rimborsi spese dei volontari e bilancio preventivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rimborsi_spese', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('descrizione');
            $table->json('voci');
            $table->decimal('totale', 10, 2);
            $table->string('stato', 20)->default('richiesto');
            $table->string('motivazione')->nullable();
            $table->foreignUuid('deciso_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamp('deciso_il')->nullable();
            $table->date('pagato_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'stato']);
        });

        Schema::create('voci_preventivo', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->unsignedSmallInteger('anno');
            $table->foreignUuid('categoria_id')->constrained('categorie_movimento')->cascadeOnDelete();
            $table->decimal('importo', 12, 2);
            $table->string('nota')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'anno', 'categoria_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voci_preventivo');
        Schema::dropIfExists('rimborsi_spese');
    }
};
