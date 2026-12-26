<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Versioni datate di informativa, regolamento e codice di condotta, e chi le ha lette. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versioni_testo', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('tipo', 30);
            // Il numero arriva con la pubblicazione: una bozza non ne ha
            $table->unsignedInteger('numero')->nullable();
            $table->string('titolo', 200);
            $table->mediumText('testo')->nullable();
            $table->text('novita')->nullable();
            $table->date('valida_dal')->nullable();
            $table->boolean('chiedi_presa_visione')->default(false);
            $table->dateTime('pubblicata_at')->nullable();
            $table->dateTime('avviso_inviato_at')->nullable();
            $table->boolean('promemoria')->default(false);
            $table->dateTime('promemoria_inviato_at')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'tipo', 'numero']);
        });

        Schema::create('prese_visione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('versione_id')->constrained('versioni_testo')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('confermata_da', 200)->nullable();
            $table->string('modo', 20);
            $table->foreignUuid('registrata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->dateTime('confermata_at');
            $table->unique(['versione_id', 'socio_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prese_visione');
        Schema::dropIfExists('versioni_testo');
    }
};
