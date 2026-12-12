<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Affiliazioni dell'associazione sportiva (modalità ASD/SSD, issue #83):
 * federazioni (FSN), discipline associate (DSA) ed enti di promozione
 * sportiva (EPS) a cui l'associazione è affiliata.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliazioni_sportive', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            // Valori ammessi: 'fsn' | 'dsa' | 'eps' | 'altro'
            $table->string('tipo', 10);
            $table->string('nome', 150);
            $table->string('sigla', 20)->nullable();
            $table->string('codice_affiliazione', 50)->nullable();
            $table->boolean('attiva')->default(true);
            $table->timestamps();

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliazioni_sportive');
    }
};
