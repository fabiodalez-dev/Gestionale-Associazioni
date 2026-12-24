<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Squadre, convocazioni e risposte di atleti e tutori. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('squadre', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->string('disciplina', 100)->nullable();
            $table->string('categoria', 100)->nullable();
            $table->boolean('attiva')->default(true);
            $table->timestamps();
        });

        Schema::create('squadra_membri', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('squadra_id')->constrained('squadre')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('ruolo', 20);
            $table->unsignedSmallInteger('maglia')->nullable();
            $table->timestamps();
            $table->unique(['squadra_id', 'socio_id']);
        });

        // Gli orari sono quelli scritti, senza fuso
        Schema::create('convocazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('squadra_id')->constrained('squadre')->cascadeOnDelete();
            $table->string('titolo', 150);
            $table->string('luogo', 255)->nullable();
            $table->dateTime('ritrovo')->nullable();
            $table->dateTime('inizio');
            $table->date('rispondi_entro');
            $table->text('note')->nullable();
            $table->boolean('annullata')->default(false);
            $table->string('risultato', 150)->nullable();
            $table->string('creata_da', 200);
            $table->timestamps();
            $table->index(['squadra_id', 'inizio']);
        });

        Schema::create('convocati', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('convocazione_id')->constrained('convocazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('stato', 20)->default('in_attesa');
            $table->string('motivo', 255)->nullable();
            $table->string('risposto_da', 200)->nullable();
            $table->timestamp('risposto_il')->nullable();
            $table->date('promemoria_il')->nullable();
            $table->timestamps();
            $table->unique(['convocazione_id', 'socio_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('convocati');
        Schema::dropIfExists('convocazioni');
        Schema::dropIfExists('squadra_membri');
        Schema::dropIfExists('squadre');
    }
};
