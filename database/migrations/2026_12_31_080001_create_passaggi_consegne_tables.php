<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Passaggio di consegne di chi lascia una carica: la persona e la lista di ciò che ha in mano. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passaggi_consegne', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->foreignUuid('utente_id')->nullable()->constrained('utenti')->nullOnDelete();
            $table->string('persona', 200);
            $table->string('incarico', 200)->nullable();
            $table->date('data');
            $table->string('stato', 20)->default('aperto');
            $table->text('note')->nullable();
            $table->dateTime('chiuso_il')->nullable();
            $table->string('chiuso_da', 200)->nullable();
            $table->timestamps();
        });

        Schema::create('passaggi_consegne_voci', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('passaggio_id')->constrained('passaggi_consegne')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->uuid('riferimento_id')->nullable();
            $table->string('titolo');
            $table->string('dettaglio')->nullable();
            $table->string('esito', 20)->default('da_fare');
            $table->string('passata_a', 200)->nullable();
            $table->string('nota', 500)->nullable();
            $table->dateTime('fatta_il')->nullable();
            $table->string('fatta_da', 200)->nullable();
            $table->timestamps();
            $table->unique(['passaggio_id', 'tipo', 'riferimento_id'], 'passaggi_consegne_voci_unica');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passaggi_consegne_voci');
        Schema::dropIfExists('passaggi_consegne');
    }
};
