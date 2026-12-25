<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scambi_turno', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Il turno di chi cerca un sostituto: resta suo finché il passaggio non è fatto
            $table->foreignUuid('assegnazione_id')->constrained('turni_assegnazioni')->cascadeOnDelete();
            $table->foreignUuid('sostituto_id')->nullable()->constrained('soci')->nullOnDelete();
            // Solo per uno scambio: il turno che il sostituto dà in cambio
            $table->foreignUuid('con_assegnazione_id')->nullable()->constrained('turni_assegnazioni')->cascadeOnDelete();
            $table->string('stato', 20)->default('cerca');
            // true finché è in corso, poi NULL: una sola richiesta aperta per turno e persona
            $table->boolean('aperto')->nullable()->default(true);
            $table->timestamps();
            $table->unique(['assegnazione_id', 'aperto'], 'uniq_scambi_turno_aperto');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scambi_turno');
    }
};
