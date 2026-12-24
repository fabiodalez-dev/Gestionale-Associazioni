<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Moduli online creati dall'associazione, con le risposte. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moduli', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('titolo', 150);
            $table->text('descrizione')->nullable();
            $table->mediumText('campi');
            $table->string('accesso', 10);
            $table->char('invito', 40);
            $table->boolean('pubblicato')->default(false);
            // Orari scritti, senza fuso
            $table->dateTime('aperto_dal')->nullable();
            $table->dateTime('aperto_al')->nullable();
            $table->unsignedInteger('limite')->nullable();
            $table->boolean('una_per_socio')->default(false);
            $table->boolean('crea_attivita')->default(false);
            $table->text('informativa');
            $table->unsignedSmallInteger('giorni_conservazione')->default(365);
            $table->timestamps();
        });

        Schema::create('moduli_risposte', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('modulo_id')->constrained('moduli')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->cascadeOnDelete();
            $table->mediumText('dati');
            $table->text('informativa');
            // Il termine accettato da chi ha risposto
            $table->dateTime('elimina_il');
            $table->timestamps();
            $table->index(['modulo_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moduli_risposte');
        Schema::dropIfExists('moduli');
    }
};
