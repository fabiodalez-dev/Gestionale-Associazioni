<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Con quale chiave o token è stata scritta una nota arrivata dall'API (#327). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('note_socio', function (Blueprint $table): void {
            $table->string('autore_etichetta', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('note_socio', function (Blueprint $table): void {
            $table->dropColumn('autore_etichetta');
        });
    }
};
