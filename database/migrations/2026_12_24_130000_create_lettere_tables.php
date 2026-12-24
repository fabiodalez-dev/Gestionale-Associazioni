<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lettere su carta ai soci: testo e destinatari. I PDF non si conservano,
 * si rifanno a ogni scarico.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lettere', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('oggetto', 200);
            $table->text('testo');
            $table->foreignUuid('creata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
            $table->index(['associazione_id', 'created_at']);
        });

        Schema::create('lettera_destinatari', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('lettera_id')->constrained('lettere')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            // Quota da pagare al momento della lettera (solleciti)
            $table->decimal('importo', 10, 2)->nullable();
            $table->timestamps();
            $table->unique(['lettera_id', 'socio_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lettera_destinatari');
        Schema::dropIfExists('lettere');
    }
};
