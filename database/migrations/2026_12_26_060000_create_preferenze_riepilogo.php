<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preferenze_riepilogo', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('utente_id')->constrained('utenti')->cascadeOnDelete();
            // 1 = lunedì, 7 = domenica; vuoto = spento
            $table->unsignedTinyInteger('giorno')->nullable();
            // Ultima settimana già lavorata, es. 202652
            $table->unsignedInteger('settimana')->nullable();
            $table->timestamps();
            // Un super admin può averne una per associazione
            $table->unique(['associazione_id', 'utente_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preferenze_riepilogo');
    }
};
