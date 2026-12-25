<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Documenti e verbali di assemblea visibili ai soci, richieste di consultazione dei libri sociali. */
return new class extends Migration
{
    public function up(): void
    {
        // Quello che oggi è interno resta interno, quello che è pubblico resta pubblico
        Schema::table('documenti', fn (Blueprint $table) => $table->boolean('visibile_ai_soci')->default(false));
        Schema::table('verbali', fn (Blueprint $table) => $table->boolean('visibile_ai_soci')->default(false));

        Schema::create('richieste_consultazione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            // Resta vero anche se l'account del tutore viene eliminato
            $table->boolean('da_tutore')->default(false);
            $table->string('richiedente', 200);
            $table->string('libro', 30);
            $table->text('dettagli')->nullable();
            $table->date('entro_il')->nullable();
            $table->string('esito', 20)->nullable();
            $table->text('risposta')->nullable();
            $table->dateTime('appuntamento_il')->nullable();
            $table->foreignUuid('verbale_id')->nullable()->constrained('verbali')->nullOnDelete();
            $table->dateTime('copia_scade_il')->nullable();
            $table->dateTime('chiusa_il')->nullable();
            $table->foreignUuid('gestita_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('richieste_consultazione');
        Schema::table('verbali', fn (Blueprint $table) => $table->dropColumn('visibile_ai_soci'));
        Schema::table('documenti', fn (Blueprint $table) => $table->dropColumn('visibile_ai_soci'));
    }
};
