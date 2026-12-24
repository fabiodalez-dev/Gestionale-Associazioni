<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lotterie, tombole e pesche di beneficenza (artt. 13 e 14 DPR 430/2001). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manifestazioni_sorte', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('raccolta_id')->nullable()->constrained('raccolte_fondi')->nullOnDelete();
            $table->string('tipo', 20);
            $table->string('nome', 150);
            // Orario scritto, senza fuso
            $table->dateTime('estrazione_il');
            $table->string('luogo', 200);
            $table->string('comune', 100);
            $table->string('finalita', 500)->nullable();
            $table->unsignedInteger('biglietti')->nullable();
            $table->decimal('prezzo', 8, 2)->nullable();
            $table->string('serie', 100)->nullable();
            $table->string('esposizione', 255)->nullable();
            $table->string('consegna', 255)->nullable();
            $table->mediumText('premi')->nullable();
            $table->mediumText('blocchetti')->nullable();
            $table->date('cauzione_scade_il')->nullable();
            $table->date('monopoli_il')->nullable();
            $table->date('comunicata_il')->nullable();
            $table->unsignedInteger('invenduti')->nullable();
            $table->string('incaricato', 200)->nullable();
            $table->date('premi_consegnati_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'estrazione_il']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manifestazioni_sorte');
    }
};
