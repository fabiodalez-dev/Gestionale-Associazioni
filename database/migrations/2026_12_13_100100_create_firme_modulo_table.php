<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firme dei moduli pubblici (modalità ASD/SSD, issue #83, fase 5): firma
 * elettronica semplice tracciata sul canvas del modulo di iscrizione o di
 * pre-iscrizione. L'immagine è un documento del socio (documento_socio_id,
 * disco privato); qui restano le prove: chi ha firmato e in che veste,
 * IP, user agent, impronta SHA-256 del testo sottoscritto e ora della firma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firme_modulo', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('socio_id')->index();
            $table->uuid('documento_socio_id')->nullable()->index();
            $table->string('firmatario_nome', 150);
            // Valori ammessi: 'interessato' | 'tutore'
            $table->string('in_qualita_di', 15);
            // Valori ammessi: 'preiscrizione' | 'rinnovo_dati' | 'iscrizione_online'
            $table->string('origine', 30);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->char('testo_hash', 64);
            $table->dateTime('firmata_at');
            $table->timestamps();

            $table->index(['associazione_id', 'firmata_at']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
            $table->foreign('documento_socio_id')->references('id')->on('documenti_socio')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('firme_modulo');
    }
};
