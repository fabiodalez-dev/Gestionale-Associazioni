<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conteggi mensili delle email (#70): log:pulisci cancella le righe di
 * email_log oltre 12 mesi e ne conserva qui solo i totali per associazione,
 * mese ('YYYY-MM') ed esito, così le statistiche restano senza conservare
 * destinatari e contenuti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_log_conteggi', function (Blueprint $table) {
            $table->id();
            $table->uuid('associazione_id');
            $table->char('mese', 7);
            $table->string('status', 10);
            $table->unsignedInteger('totale')->default(0);

            $table->unique(['associazione_id', 'mese', 'status'], 'uq_email_log_conteggi');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_log_conteggi');
    }
};
