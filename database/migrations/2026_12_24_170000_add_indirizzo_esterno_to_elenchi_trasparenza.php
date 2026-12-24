<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Elenco pubblicato fuori dal sito dell'associazione: l'indirizzo della pagina. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('elenchi_trasparenza', function (Blueprint $table): void {
            $table->string('indirizzo_esterno', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('elenchi_trasparenza', function (Blueprint $table): void {
            $table->dropColumn('indirizzo_esterno');
        });
    }
};
