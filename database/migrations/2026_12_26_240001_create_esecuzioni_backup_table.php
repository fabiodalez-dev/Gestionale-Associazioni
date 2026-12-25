<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Esito di ogni backup dell'installazione, pianificato o chiesto a mano. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('esecuzioni_backup', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('stato', 15)->index();
            $table->string('file')->nullable();
            $table->string('errore', 500)->nullable();
            $table->foreignUuid('utente_id')->nullable()->constrained('utenti')->nullOnDelete();
            $table->dateTime('iniziato_il')->nullable();
            $table->dateTime('finito_il')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esecuzioni_backup');
    }
};
