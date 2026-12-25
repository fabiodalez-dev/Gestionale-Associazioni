<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Evento annullato o rinviato: resta dov'era pubblicato, con la data di prima
 * e l'avviso, e ogni prenotazione ricorda la risposta al rinvio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            $table->dateTime('annullato_at')->nullable();
            $table->dateTime('rinviato_at')->nullable();
            $table->dateTime('rinviato_dal')->nullable();
            $table->date('rinvio_entro')->nullable();
            $table->string('avviso_cambio', 500)->nullable();
            // SEQUENCE dei calendari: cresce a ogni cambio di data, luogo o stato
            $table->unsignedInteger('revisione')->default(0);
        });
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->string('rinvio_risposta', 12)->nullable();
            $table->dateTime('rinvio_risposta_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->dropColumn(['rinvio_risposta', 'rinvio_risposta_at']);
        });
        Schema::table('eventi', function (Blueprint $table): void {
            $table->dropColumn(['annullato_at', 'rinviato_at', 'rinviato_dal', 'rinvio_entro', 'avviso_cambio', 'revisione']);
        });
    }
};
