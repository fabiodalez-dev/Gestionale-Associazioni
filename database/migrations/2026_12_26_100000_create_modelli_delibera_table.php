<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Testi di delibera dell'associazione: propri, o al posto di un predefinito (codice). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modelli_delibera', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('codice', 40)->nullable();
            $table->string('nome', 150);
            $table->text('testo');
            $table->timestamps();
            $table->unique(['associazione_id', 'codice']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modelli_delibera');
    }
};
