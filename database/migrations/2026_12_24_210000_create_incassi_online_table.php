<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Incassi online: commissione trattenuta dal gateway e accredito in banca. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incassi_online', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('movimento_id')->unique()->constrained('movimenti')->cascadeOnDelete();
            $table->string('gateway', 20);
            $table->string('transazione', 191);
            $table->date('data');
            $table->decimal('lordo', 12, 2);
            // Vuota finché il gateway non la comunica
            $table->decimal('commissione', 12, 2)->nullable();
            // Calcolata da un accredito: se si elimina l'accredito va rifatta
            $table->boolean('commissione_ricavata')->default(false);
            $table->foreignUuid('giroconto_id')->nullable()->constrained('giroconti')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incassi_online');
    }
};
