<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tesseramenti sportivi dei soci (modalità ASD/SSD, issue #83): la tessera
 * di federazione o ente di promozione, per stagione (anno di inizio, come
 * anno_validita delle tessere associative). ente_nome è una copia del nome
 * dell'affiliazione al momento del tesseramento: resta anche se
 * l'affiliazione viene eliminata.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tesseramenti_sportivi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('socio_id');
            $table->uuid('affiliazione_id')->nullable()->index();
            $table->string('ente_nome', 150);
            $table->string('numero_tessera', 50)->nullable();
            $table->string('disciplina', 100)->nullable();
            // Valori ammessi: 'atleta' | 'tecnico' | 'dirigente' | 'giudice' | 'altro'
            $table->string('qualifica_sportiva', 30);
            $table->boolean('agonista')->default(false);
            $table->integer('stagione');
            $table->date('data_inizio')->nullable();
            $table->date('data_scadenza')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'stagione']);
            $table->index(['socio_id', 'stagione']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
            $table->foreign('affiliazione_id')->references('id')->on('affiliazioni_sportive')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tesseramenti_sportivi');
    }
};
