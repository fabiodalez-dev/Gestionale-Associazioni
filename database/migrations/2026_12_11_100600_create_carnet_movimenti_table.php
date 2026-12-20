<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Movimenti dei carnet (modalità ASD/SSD, issue #83): registro in sola
 * aggiunta. quantita è con segno (scalo -1, ricarica e storno positivi,
 * rettifica in un senso o nell'altro). storno_di_id è unico: uno scalo si
 * storna una volta sola, anche con un doppio invio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carnet_movimenti', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('carnet_id')->index();
            // Valori ammessi: 'scalo' | 'ricarica' | 'storno' | 'rettifica'
            $table->string('tipo', 20);
            $table->smallInteger('quantita');
            $table->uuid('evento_id')->nullable()->index();
            $table->uuid('presenza_sede_id')->nullable()->index();
            $table->uuid('storno_di_id')->nullable()->unique();
            $table->uuid('registrato_da')->nullable()->index();
            $table->string('nota', 255)->nullable();
            $table->timestamps();

            $table->index('associazione_id');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('carnet_id')->references('id')->on('carnet')->cascadeOnDelete();
            $table->foreign('evento_id')->references('id')->on('eventi')->nullOnDelete();
            $table->foreign('presenza_sede_id')->references('id')->on('presenze_sede')->nullOnDelete();
            $table->foreign('registrato_da')->references('id')->on('utenti')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carnet_movimenti');
    }
};
