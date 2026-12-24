<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Registro degli infortuni, con il termine per la denuncia preso dalla polizza. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polizze_volontari', function (Blueprint $table): void {
            $table->unsignedSmallInteger('giorni_denuncia')->nullable();
        });

        Schema::create('sinistri', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Se il socio viene eliminato il fatto resta, con il nome scritto nei dati
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->foreignUuid('polizza_id')->nullable()->constrained('polizze_volontari')->nullOnDelete();
            $table->foreignUuid('protocollo_id')->nullable()->constrained('protocollo')->nullOnDelete();
            // L'orario è quello scritto, senza fuso
            $table->dateTime('accaduto_il');
            // Cifrati: persona, fatto, lesioni, testimoni
            $table->mediumText('dati');
            $table->date('denuncia_entro')->nullable();
            $table->date('denunciato_il')->nullable();
            $table->date('chiuso_il')->nullable();
            $table->string('registrato_da', 200);
            $table->timestamps();
            $table->index(['associazione_id', 'accaduto_il']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sinistri');
        Schema::table('polizze_volontari', fn (Blueprint $table) => $table->dropColumn('giorni_denuncia'));
    }
};
