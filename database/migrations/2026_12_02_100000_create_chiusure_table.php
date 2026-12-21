<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calendario chiusure (#34): giorni o periodi in cui l'associazione, o una
 * sola sede, è chiusa. Le festività nazionali non stanno qui: si calcolano
 * da regole (App\Support\FestivitaItaliane). annuale = la chiusura si ripete
 * negli stessi giorni ogni anno; sospesa = resta in elenco ma non chiude.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chiusure', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->cascadeOnDelete();
            $table->string('descrizione', 150);
            $table->date('dal');
            $table->date('al');
            $table->boolean('annuale')->default(false);
            $table->boolean('sospesa')->default(false);
            $table->timestamps();

            $table->index(['associazione_id', 'dal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chiusure');
    }
};
