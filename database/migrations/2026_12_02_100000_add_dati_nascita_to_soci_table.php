<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dati di nascita del socio ricavabili dal codice fiscale (issue #59):
 * sesso, comune (o Stato estero) di nascita, sigla della provincia ("EE" per
 * l'estero) e codice catastale. Tutti facoltativi: i soci già presenti restano
 * come sono e vengono compilati solo quando si salva un codice fiscale valido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->char('sesso', 1)->nullable()->after('data_nascita');
            $table->string('luogo_nascita', 100)->nullable()->after('sesso');
            $table->char('provincia_nascita', 2)->nullable()->after('luogo_nascita');
            $table->char('codice_catastale_nascita', 4)->nullable()->after('provincia_nascita');
        });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->dropColumn(['sesso', 'luogo_nascita', 'provincia_nascita', 'codice_catastale_nascita']);
        });
    }
};
