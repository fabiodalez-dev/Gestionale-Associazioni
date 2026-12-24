<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Archivi completi dell'associazione: chi li ha chiesti, a che punto sono e quando si cancellano. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('esportazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('utente_id')->nullable()->constrained('utenti')->nullOnDelete();
            $table->string('richiesta_da', 200);
            $table->string('stato', 15);
            $table->mediumText('avanzamento')->nullable();
            $table->text('parti')->nullable();
            $table->dateTime('scade_il')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esportazioni');
    }
};
