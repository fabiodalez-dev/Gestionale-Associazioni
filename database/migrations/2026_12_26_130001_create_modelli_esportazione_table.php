<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modelli di esportazione dei soci: colonne, ordine, intestazioni e formato. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modelli_esportazione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Vuoto: modello condiviso. I privati spariscono con il loro utente:
            // con il campo svuotato diventerebbero di tutti
            $table->foreignUuid('user_id')->nullable()->constrained('utenti')->cascadeOnDelete();
            $table->string('nome', 120);
            $table->string('formato', 4)->default('xlsx');
            $table->string('separatore', 3)->default(';');
            $table->string('formato_data', 10)->default('d/m/Y');
            $table->boolean('con_intestazioni')->default(true);
            $table->json('colonne');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modelli_esportazione');
    }
};
