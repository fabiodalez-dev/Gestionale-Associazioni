<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Azioni esterne: pulsanti che chiamano un altro programma, e registro delle chiamate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('azioni_esterne', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 60);
            $table->string('icona', 50);
            $table->json('posizioni');
            $table->string('url', 500);
            $table->text('segreto');
            $table->boolean('attivo')->default(true);
            $table->timestamps();
        });

        // Il registro resta anche se l'azione o l'operatore vengono eliminati
        Schema::create('azioni_esterne_chiamate', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('azione_id')->nullable()->constrained('azioni_esterne')->nullOnDelete();
            $table->foreignUuid('utente_id')->nullable()->constrained('utenti')->nullOnDelete();
            $table->string('azione_nome', 60);
            $table->string('origine', 10);
            $table->unsignedSmallInteger('numero_soci')->default(0);
            $table->string('stato', 20)->default('in_corso');
            $table->unsignedSmallInteger('codice_http')->nullable();
            $table->string('errore')->nullable();
            $table->char('gettone_hash', 64)->unique();
            $table->dateTime('gettone_scade_il');
            $table->dateTime('gettone_usato_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('azioni_esterne_chiamate');
        Schema::dropIfExists('azioni_esterne');
    }
};
