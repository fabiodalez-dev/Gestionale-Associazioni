<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ciò che i volontari raccontano di un turno, una riga per volta con chi l'ha scritta (#422). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('turni_contributi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('turno_id')->constrained('turni')->cascadeOnDelete();
            // Il racconto del turno resta anche quando i dati di chi l'ha scritto si tolgono
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->text('testo');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('turni_contributi');
    }
};
