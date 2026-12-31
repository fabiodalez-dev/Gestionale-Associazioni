<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Segnalazioni raccolte con i moduli online: risposte senza socio e istruttoria interna (#421). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moduli', function (Blueprint $table): void {
            $table->boolean('senza_socio')->default(false);
            $table->boolean('istruttoria')->default(false);
        });
        Schema::table('moduli_risposte', function (Blueprint $table): void {
            $table->string('stato', 20)->default('nuova');
            $table->text('nota_interna')->nullable();
            $table->foreignUuid('progetto_id')->nullable()->constrained('progetti')->nullOnDelete();
            // La registrazione di protocollo resta anche quando la risposta si cancella
            $table->foreignUuid('protocollo_id')->nullable()->constrained('protocollo')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('moduli_risposte', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('protocollo_id');
            $table->dropConstrainedForeignId('progetto_id');
            $table->dropColumn(['stato', 'nota_interna']);
        });
        Schema::table('moduli', function (Blueprint $table): void {
            $table->dropColumn(['senza_socio', 'istruttoria']);
        });
    }
};
