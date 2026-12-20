<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Istruttori e tecnici (#103, parte della #83): anagrafica con tariffa oraria,
 * collegabile a un socio, e registro delle ore. Ogni riga del registro
 * conserva la tariffa applicata e il compenso calcolato, così un cambio di
 * tariffa dell'istruttore non riscrive le ore già registrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('istruttori', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->string('nome', 100);
            $table->string('cognome', 100);
            $table->string('codice_fiscale', 16)->nullable();
            $table->string('qualifica', 150)->nullable();
            $table->string('disciplina', 150)->nullable();
            $table->decimal('tariffa_oraria', 8, 2)->default(0);
            $table->boolean('attivo')->default(true);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'attivo']);
        });

        Schema::create('ore_istruttori', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('istruttore_id')->constrained('istruttori')->cascadeOnDelete();
            $table->foreignUuid('evento_id')->nullable()->constrained('eventi')->nullOnDelete();
            $table->date('data');
            $table->decimal('ore', 6, 2);
            $table->decimal('tariffa_oraria', 8, 2);
            $table->decimal('compenso', 10, 2);
            $table->string('descrizione', 255)->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'data']);
            $table->index(['istruttore_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ore_istruttori');
        Schema::dropIfExists('istruttori');
    }
};
