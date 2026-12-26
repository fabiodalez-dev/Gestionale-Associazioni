<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Eliminando il socio o l'associazione spariscono anche queste righe
        Schema::create('plugin_registro_visite_visite', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni', indexName: 'plugin_rv_visite_associazione')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci', indexName: 'plugin_rv_visite_socio')->cascadeOnDelete();
            $table->date('giorno');
            $table->string('nota', 200)->nullable();
            $table->timestamps();
        });
        Schema::create('plugin_registro_visite_impostazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->unique('plugin_rv_impostazioni_unica')->constrained('associazioni', indexName: 'plugin_rv_impostazioni_associazione')->cascadeOnDelete();
            $table->string('nota', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_registro_visite_impostazioni');
        Schema::dropIfExists('plugin_registro_visite_visite');
    }
};
