<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro dei volontari e polizze, protocollo, pratiche di RUNTS e Registro dello sport.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registro_volontari', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->string('sezione', 20)->default('stabile');
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->string('nome', 100);
            $table->string('cognome', 100);
            $table->string('codice_fiscale', 16)->nullable();
            $table->string('nato_a', 150)->nullable();
            $table->date('nato_il')->nullable();
            $table->string('residenza');
            $table->date('iniziato_il');
            $table->date('cessato_il')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'numero']);
        });

        Schema::create('polizze_volontari', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('compagnia', 150);
            $table->string('numero', 60);
            $table->string('tipo', 20)->default('collettiva');
            $table->string('copertura', 20)->default('tutti');
            $table->unsignedSmallInteger('persone')->nullable();
            $table->date('dal');
            $table->date('al');
            $table->timestamps();
        });

        Schema::create('protocollo', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->unsignedSmallInteger('anno');
            $table->unsignedInteger('numero');
            $table->string('verso', 10);
            $table->string('mezzo', 20);
            $table->date('data');
            $table->string('corrispondente', 200);
            $table->string('oggetto');
            $table->string('riferimento', 100)->nullable();
            $table->timestamp('annullata_il')->nullable();
            $table->string('motivo_annullo')->nullable();
            $table->foreignUuid('registrata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
            $table->unique(['associazione_id', 'anno', 'numero']);
        });

        Schema::create('pratiche_registri', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->date('evento_il');
            $table->json('documenti')->nullable();
            $table->date('inviata_il')->nullable();
            $table->string('numero_pratica', 60)->nullable();
            $table->date('conclusa_il')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pratiche_registri');
        Schema::dropIfExists('protocollo');
        Schema::dropIfExists('polizze_volontari');
        Schema::dropIfExists('registro_volontari');
    }
};
