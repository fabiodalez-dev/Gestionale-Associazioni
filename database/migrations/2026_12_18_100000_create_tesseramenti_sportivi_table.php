<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tesseramento sportivo per ASD e SSD (#100, parte della #83).
 *
 * - soci.tipo_adesione: socio, tesserato o socio e tesserato. È un dato della
 *   persona e decide chi entra in assemblea e nel libro soci (il solo
 *   tesserato no). I soci esistenti restano "socio".
 * - tesseramenti_sportivi: tabella figlia del socio, perché una persona può
 *   essere tesserata con più enti o per più discipline nella stessa stagione
 *   (per esempio FSN per l'agonistica ed EPS per un'altra disciplina) e le
 *   stagioni passate restano come storico invece di essere sovrascritte.
 *   L'ente è un nome libero con il suo tipo (CONI, FSN, DSA, EPS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            // Valori ammessi: vedi Socio::TIPI_ADESIONE
            $table->string('tipo_adesione', 20)->default('socio')->after('stato');
            $table->index(['associazione_id', 'tipo_adesione']);
        });

        Schema::create('tesseramenti_sportivi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id')->index();
            $table->uuid('socio_id')->index();
            // Valori ammessi: vedi TesseramentoSportivo::TIPI_ENTE
            $table->string('ente_tipo', 10);
            $table->string('ente_nome', 150);
            $table->string('numero_tessera', 50)->nullable();
            $table->string('disciplina', 100)->nullable();
            // Etichetta della stagione sportiva, per esempio 2026/2027
            $table->string('stagione', 20)->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'ente_tipo', 'ente_nome'], 'idx_tess_sportivi_ente');
            $table->index(['associazione_id', 'stagione'], 'idx_tess_sportivi_stagione');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tesseramenti_sportivi');

        Schema::table('soci', function (Blueprint $table): void {
            $table->dropIndex(['associazione_id', 'tipo_adesione']);
            $table->dropColumn('tipo_adesione');
        });
    }
};
