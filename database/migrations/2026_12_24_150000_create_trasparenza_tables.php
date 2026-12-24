<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contributi pubblici ricevuti e compensi, da pubblicare in Trasparenza un anno alla volta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('elenchi_trasparenza', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->unsignedSmallInteger('anno');
            $table->timestamp('pubblicato_il')->nullable();
            $table->foreignUuid('pubblicato_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
            $table->unique(['associazione_id', 'tipo', 'anno']);
        });

        Schema::create('voci_trasparenza', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('elenco_id')->constrained('elenchi_trasparenza')->cascadeOnDelete();
            $table->string('soggetto', 200);
            $table->string('codice_fiscale', 16)->nullable();
            $table->decimal('importo', 12, 2);
            $table->date('incassato_il')->nullable();
            $table->string('causale', 500);
            $table->foreignUuid('movimento_id')->nullable()->constrained('movimenti')->nullOnDelete();
            // Resta vero anche se poi il movimento si elimina
            $table->boolean('da_prima_nota')->default(false);
            $table->timestamps();
            $table->unique(['elenco_id', 'movimento_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voci_trasparenza');
        Schema::dropIfExists('elenchi_trasparenza');
    }
};
