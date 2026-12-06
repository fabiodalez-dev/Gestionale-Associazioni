<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisione inventariale delle attrezzature (issue #64).
 *
 * - revisioni_inventario: la sessione di conta, con il perimetro scelto
 *   (sede, categoria, spazio o ubicazione) e l'esito della chiusura.
 * - revisioni_inventario_righe: lo snapshot congelato all'apertura (nome,
 *   codice, spazio, pezzi attesi e in prestito) con i contatori delle letture.
 * - revisioni_inventario_letture: ogni lettura (scanner, lettore USB, file)
 *   con l'esito della classificazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revisioni_inventario', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id')->index();
            $table->string('nome', 150);
            $table->uuid('sede_id')->nullable();
            $table->string('filtro_categoria', 100)->nullable();
            $table->uuid('filtro_spazio_id')->nullable();
            $table->string('filtro_ubicazione', 200)->nullable();
            // Valori ammessi: RevisioneInventario::STATO_APERTA | STATO_CHIUSA
            $table->string('stato', 20)->default('aperta');
            $table->uuid('aperta_da')->nullable();
            $table->uuid('chiusa_da')->nullable();
            $table->timestamp('chiusa_at')->nullable();
            // Cosa è stato fatto dei pezzi mancanti alla chiusura ('nessuna_azione'|'segnati_persi')
            $table->string('esito_mancanti', 30)->nullable();
            $table->timestamps();

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('sede_id')->references('id')->on('sedi')->nullOnDelete();
            $table->foreign('filtro_spazio_id')->references('id')->on('spazi')->nullOnDelete();
            $table->foreign('aperta_da')->references('id')->on('utenti')->nullOnDelete();
            $table->foreign('chiusa_da')->references('id')->on('utenti')->nullOnDelete();
        });

        Schema::create('revisioni_inventario_righe', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id')->index();
            $table->uuid('revisione_id');
            $table->uuid('attrezzatura_id')->nullable();
            // Snapshot congelato all'apertura: il report resta uguale anche se
            // l'attrezzatura viene poi modificata o eliminata
            $table->string('nome', 150);
            $table->string('codice_inventario', 40)->nullable();
            $table->string('categoria', 100)->nullable();
            $table->uuid('spazio_id')->nullable();
            $table->string('spazio_nome', 150)->nullable();
            $table->string('ubicazione', 200)->nullable();
            $table->unsignedInteger('attese')->default(0);
            $table->unsignedInteger('in_prestito')->default(0);
            $table->unsignedInteger('trovate')->default(0);
            $table->unsignedInteger('fuori_posto')->default(0);
            $table->timestamps();

            $table->unique(['revisione_id', 'attrezzatura_id'], 'uq_revisioni_righe_attrezzatura');
            $table->index(['revisione_id', 'codice_inventario'], 'idx_revisioni_righe_codice');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('revisione_id')->references('id')->on('revisioni_inventario')->cascadeOnDelete();
            $table->foreign('attrezzatura_id')->references('id')->on('attrezzature')->nullOnDelete();
        });

        Schema::create('revisioni_inventario_letture', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id')->index();
            $table->uuid('revisione_id');
            $table->uuid('riga_id')->nullable();
            $table->string('codice', 255);
            $table->uuid('attrezzatura_id')->nullable();
            // Valori ammessi: vedi RevisioneInventarioLettura::ESITI
            $table->string('esito', 20);
            // Valori ammessi: 'usb' | 'camera' | 'file' (RevisioneInventarioLettura::SORGENTE_*)
            $table->string('sorgente', 10);
            $table->uuid('spazio_rilevato_id')->nullable();
            $table->uuid('utente_id')->nullable();
            $table->timestamps();

            $table->index(['revisione_id', 'esito'], 'idx_revisioni_letture_esito');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('revisione_id')->references('id')->on('revisioni_inventario')->cascadeOnDelete();
            $table->foreign('riga_id')->references('id')->on('revisioni_inventario_righe')->nullOnDelete();
            $table->foreign('attrezzatura_id')->references('id')->on('attrezzature')->nullOnDelete();
            $table->foreign('spazio_rilevato_id')->references('id')->on('spazi')->nullOnDelete();
            $table->foreign('utente_id')->references('id')->on('utenti')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revisioni_inventario_letture');
        Schema::dropIfExists('revisioni_inventario_righe');
        Schema::dropIfExists('revisioni_inventario');
    }
};
