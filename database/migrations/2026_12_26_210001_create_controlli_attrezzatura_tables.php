<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Controlli periodici delle attrezzature e interventi fatti. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('controlli_attrezzatura', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('attrezzatura_id')->constrained('attrezzature')->cascadeOnDelete();
            $table->string('tipo', 100);
            // Vuoto: si fa una volta sola
            $table->unsignedSmallInteger('ogni_mesi')->nullable();
            $table->date('prossima_data')->nullable();
            $table->string('fornitore', 150)->nullable();
            $table->decimal('costo_previsto', 10, 2)->nullable();
            // Vuoto: nessun promemoria
            $table->unsignedSmallInteger('promemoria_giorni')->nullable();
            $table->dateTime('promemoria_inviato_at')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'prossima_data']);
        });

        Schema::create('interventi_attrezzatura', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('attrezzatura_id')->constrained('attrezzature')->cascadeOnDelete();
            $table->foreignUuid('controllo_id')->nullable()->constrained('controlli_attrezzatura')->nullOnDelete();
            $table->string('descrizione', 150);
            $table->date('data');
            $table->decimal('costo', 10, 2)->nullable();
            $table->text('nota')->nullable();
            // Data del controllo prima e dopo l'intervento: eliminandolo si torna indietro
            $table->date('scadenza_precedente')->nullable();
            $table->date('prossima_data')->nullable();
            $table->string('registrato_da', 200);
            $table->timestamps();
            $table->index(['attrezzatura_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interventi_attrezzatura');
        Schema::dropIfExists('controlli_attrezzatura');
    }
};
