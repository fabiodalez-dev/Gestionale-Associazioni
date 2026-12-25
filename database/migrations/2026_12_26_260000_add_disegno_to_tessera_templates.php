<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Disegno della tessera formato carta: in uso, bozza e numero di salvataggio. */
    public function up(): void
    {
        Schema::table('tessera_templates', function (Blueprint $table) {
            // NULL = tessera classica
            $table->json('disegno')->nullable();
            $table->json('disegno_bozza')->nullable();
            // Cresce a ogni salvataggio: chi parte da un numero vecchio viene avvisato
            $table->unsignedInteger('disegno_versione')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('tessera_templates', function (Blueprint $table) {
            $table->dropColumn(['disegno', 'disegno_bozza', 'disegno_versione']);
        });
    }
};
