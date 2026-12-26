<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dati dei mezzi (targa e chilometri) e fogli di viaggio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attrezzature', function (Blueprint $table): void {
            $table->boolean('mezzo')->default(false);
            $table->string('targa', 15)->nullable();
            $table->unsignedInteger('chilometri')->nullable();
        });

        Schema::create('viaggi_mezzo', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('attrezzatura_id')->constrained('attrezzature')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            // Solo per chi non è socio: il nome del socio si legge dalla sua scheda
            $table->string('autista', 150)->nullable();
            $table->foreignUuid('progetto_id')->nullable()->constrained('progetti')->nullOnDelete();
            $table->string('motivo', 255)->nullable();
            $table->dateTime('partito_il');
            // Quelli del mezzo prima di partire: annullando il viaggio tornano loro
            $table->unsignedInteger('km_prima')->nullable();
            $table->unsignedInteger('km_partenza');
            $table->dateTime('rientrato_il')->nullable();
            $table->unsignedInteger('km_rientro')->nullable();
            $table->timestamps();
            $table->index(['attrezzatura_id', 'partito_il']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viaggi_mezzo');
        Schema::table('attrezzature', function (Blueprint $table): void {
            $table->dropColumn(['mezzo', 'targa', 'chilometri']);
        });
    }
};
