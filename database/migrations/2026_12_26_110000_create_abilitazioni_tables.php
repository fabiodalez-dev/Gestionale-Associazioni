<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Formazione, abilitazioni e controlli delle persone, con i requisiti di mansioni e corsi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipi_abilitazione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->unsignedSmallInteger('durata_mesi')->nullable();
            // Dato giudiziario: si registra solo la data del controllo
            $table->boolean('riservata')->default(false);
            $table->timestamps();
            $table->unique(['associazione_id', 'nome']);
        });

        Schema::create('abilitazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('tipo_id')->constrained('tipi_abilitazione')->cascadeOnDelete();
            // Un socio oppure un istruttore che non è socio
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('istruttore_id')->nullable()->constrained('istruttori')->cascadeOnDelete();
            $table->date('conseguita_il');
            $table->date('scade_il')->nullable();
            $table->string('ente', 200)->nullable();
            $table->string('registrata_da', 200);
            // Ultimo promemoria partito: giorni prima della scadenza
            $table->unsignedSmallInteger('promemoria')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'scade_il']);
        });

        Schema::create('mansione_requisiti', function (Blueprint $table): void {
            $table->foreignUuid('mansione_id')->constrained('mansioni')->cascadeOnDelete();
            $table->foreignUuid('tipo_id')->constrained('tipi_abilitazione')->cascadeOnDelete();
            $table->primary(['mansione_id', 'tipo_id']);
        });

        Schema::create('corso_requisiti', function (Blueprint $table): void {
            $table->foreignUuid('corso_id')->constrained('corsi')->cascadeOnDelete();
            $table->foreignUuid('tipo_id')->constrained('tipi_abilitazione')->cascadeOnDelete();
            $table->primary(['corso_id', 'tipo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corso_requisiti');
        Schema::dropIfExists('mansione_requisiti');
        Schema::dropIfExists('abilitazioni');
        Schema::dropIfExists('tipi_abilitazione');
    }
};
