<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tariffe ed extra di un evento; ogni prenotazione ricorda cosa ha scelto e a che prezzo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tariffe_evento', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('evento_id')->constrained('eventi')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->decimal('prezzo', 10, 2);
            // Un extra (pranzo, bus) si aggiunge ai posti e non ne occupa
            $table->boolean('extra')->default(false);
            $table->boolean('riservata_soci')->default(false);
            $table->unsignedInteger('quantita_massima')->nullable();
            $table->boolean('attiva')->default(true);
            $table->timestamps();
        });

        Schema::create('prenotazione_righe', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('prenotazione_id')->constrained('prenotazioni')->cascadeOnDelete();
            $table->foreignUuid('tariffa_id')->nullable()->constrained('tariffe_evento')->nullOnDelete();
            $table->string('nome', 100);
            $table->decimal('prezzo', 10, 2);
            $table->unsignedInteger('quantita');
            $table->boolean('extra')->default(false);
            $table->timestamps();
        });

        // Prezzo unico messo da parte finché ci sono tariffe
        Schema::table('eventi', fn (Blueprint $table) => $table->decimal('prezzo_senza_tariffe', 10, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('eventi', fn (Blueprint $table) => $table->dropColumn('prezzo_senza_tariffe'));
        Schema::dropIfExists('prenotazione_righe');
        Schema::dropIfExists('tariffe_evento');
    }
};
