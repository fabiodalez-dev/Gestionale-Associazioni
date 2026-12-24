<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spazi prenotabili dai soci: regole e tariffa sullo spazio; socio, stato,
 * importo e pagamento sulla prenotazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spazi', function (Blueprint $table): void {
            $table->boolean('prenotabile_soci')->default(false);
            $table->boolean('soci_approvazione')->default(false);
            $table->string('soci_dalle', 5)->nullable();
            $table->string('soci_alle', 5)->nullable();
            // Giorni ISO (1 lunedì … 7 domenica); vuoto = tutti
            $table->json('soci_giorni')->nullable();
            $table->unsignedSmallInteger('soci_durata')->default(60);
            $table->unsignedSmallInteger('soci_anticipo_giorni')->default(30);
            $table->unsignedTinyInteger('soci_max_settimana')->nullable();
            $table->decimal('soci_tariffa', 8, 2)->default(0);
            $table->unsignedSmallInteger('soci_ore_annullo')->default(24);
            // Ore per pagare, poi l'orario si libera; vuoto = nessun limite
            $table->unsignedSmallInteger('soci_ore_pagamento')->nullable();
            $table->string('soci_natura', 20)->nullable();
        });

        Schema::table('prenotazioni_spazi', function (Blueprint $table): void {
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->string('stato', 20)->default('confermata');
            $table->decimal('importo', 8, 2)->nullable();
            $table->foreignUuid('quota_id')->nullable()->constrained('quote')->nullOnDelete();
            $table->dateTime('paga_entro')->nullable()->index();
            $table->timestamp('promemoria_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prenotazioni_spazi', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('socio_id');
            $table->dropConstrainedForeignId('quota_id');
            $table->dropIndex(['paga_entro']);
            $table->dropColumn(['stato', 'importo', 'paga_entro', 'promemoria_at']);
        });
        Schema::table('spazi', fn (Blueprint $table) => $table->dropColumn(['prenotabile_soci', 'soci_approvazione', 'soci_dalle', 'soci_alle', 'soci_giorni', 'soci_durata',
            'soci_anticipo_giorni', 'soci_max_settimana', 'soci_tariffa', 'soci_ore_annullo', 'soci_ore_pagamento', 'soci_natura']));
    }
};
