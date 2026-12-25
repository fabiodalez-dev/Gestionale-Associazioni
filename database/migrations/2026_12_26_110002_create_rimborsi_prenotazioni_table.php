<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rimborsi da fare per gli eventi annullati o rinviati: uno per versamento. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rimborsi_prenotazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->nullOnDelete();
            $table->foreignUuid('evento_id')->constrained('eventi')->cascadeOnDelete();
            $table->foreignUuid('prenotazione_id')->constrained('prenotazioni')->cascadeOnDelete();
            // Vuoto se la prenotazione è stata pagata in una volta sola
            $table->foreignUuid('pagamento_prenotazione_id')->nullable()->constrained('pagamenti_prenotazione')->cascadeOnDelete();
            // Id del versamento (acconto, saldo o prenotazione intera): un versamento si rimborsa una volta
            $table->uuid('versamento_id')->unique();
            $table->decimal('importo', 10, 2);
            $table->string('motivo', 100);
            $table->string('stato', 15)->default('da_fare');
            $table->string('metodo', 20)->nullable();
            $table->date('rimborsato_il')->nullable();
            $table->string('nota', 255)->nullable();
            $table->foreignUuid('chiuso_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->dateTime('chiuso_at')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'stato']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rimborsi_prenotazioni');
    }
};
