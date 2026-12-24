<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Acconto e saldo di una prenotazione: due pagamenti distinti, ciascuno con la sua ricevuta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            // Vuoto = si paga tutto subito
            $table->unsignedTinyInteger('acconto_percentuale')->nullable();
            $table->unsignedSmallInteger('saldo_giorni_prima')->default(7);
            $table->boolean('acconto_rimborsabile')->default(true);
        });

        Schema::create('pagamenti_prenotazione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('prenotazione_id')->constrained('prenotazioni')->cascadeOnDelete();
            $table->string('tipo', 10);
            $table->decimal('importo', 10, 2);
            $table->date('entro')->nullable();
            // Com'era scritto sull'evento quando la persona ha prenotato
            $table->boolean('rimborsabile')->default(true);
            $table->string('gateway', 20)->nullable();
            $table->string('gateway_transaction_id')->nullable();
            $table->dateTime('pagato_at')->nullable();
            $table->date('sollecitato_il')->nullable();
            $table->timestamps();
            $table->unique(['prenotazione_id', 'tipo']);
        });

        Schema::table('ricevute', function (Blueprint $table): void {
            $table->foreignUuid('pagamento_prenotazione_id')->nullable()->unique()->constrained('pagamenti_prenotazione')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table): void {
            $table->dropForeign(['pagamento_prenotazione_id']);
            $table->dropUnique(['pagamento_prenotazione_id']);
            $table->dropColumn('pagamento_prenotazione_id');
        });
        Schema::dropIfExists('pagamenti_prenotazione');
        Schema::table('eventi', fn (Blueprint $table) => $table->dropColumn(['acconto_percentuale', 'saldo_giorni_prima', 'acconto_rimborsabile']));
    }
};
