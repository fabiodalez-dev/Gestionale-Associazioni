<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Convenzioni, materiale consegnato ai soci e dispositivi per le notifiche push.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convenzioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->string('vantaggio');
            $table->text('descrizione')->nullable();
            $table->string('indirizzo')->nullable();
            $table->string('contatto')->nullable();
            $table->string('sito', 500)->nullable();
            $table->date('dal')->nullable();
            $table->date('al')->nullable();
            $table->boolean('sul_sito')->default(false);
            $table->timestamps();
        });

        Schema::create('articoli_materiale', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->json('taglie')->nullable();
            $table->boolean('da_restituire')->default(false);
            $table->boolean('archiviato')->default(false);
            $table->timestamps();
        });

        Schema::create('consegne_materiale', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('articolo_id')->constrained('articoli_materiale')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('taglia', 20)->nullable();
            $table->unsignedSmallInteger('quantita')->default(1);
            $table->date('consegnato_il')->nullable();
            $table->date('reso_il')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['articolo_id', 'taglia']);
        });

        Schema::create('iscrizioni_push', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('impronta', 64);
            $table->text('endpoint');
            $table->string('p256dh', 120);
            $table->string('auth', 40);
            $table->timestamps();
            $table->unique('impronta');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iscrizioni_push');
        Schema::dropIfExists('consegne_materiale');
        Schema::dropIfExists('articoli_materiale');
        Schema::dropIfExists('convenzioni');
    }
};
