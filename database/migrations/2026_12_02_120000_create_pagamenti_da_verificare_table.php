<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pagamenti doppi da verificare (issue #62): secondo incasso su una quota già
 * pagata (webhook arrivato dopo il pagamento in sede, oppure pagamento
 * manuale registrato comunque). Il vincolo unico su gateway + transaction_id
 * rende idempotente il replay dei webhook; per i pagamenti manuali
 * transaction_id resta NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagamenti_da_verificare', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('quota_id')->nullable();
            $table->uuid('socio_id')->nullable();
            $table->string('gateway', 50);
            $table->string('transaction_id')->nullable();
            $table->decimal('importo', 10, 2)->nullable();
            $table->dateTime('ricevuto_il');
            $table->string('stato', 20)->default('da_verificare');
            $table->text('nota')->nullable();
            $table->uuid('registrato_da')->nullable();
            $table->uuid('risolto_da')->nullable();
            $table->dateTime('risolto_il')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'transaction_id'], 'uq_pagamenti_da_verificare_transazione');
            $table->index(['associazione_id', 'stato']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('quota_id')->references('id')->on('quote')->nullOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagamenti_da_verificare');
    }
};
