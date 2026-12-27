<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rate con importo e data scelti a mano nei piani a periodo: elenco di
 * {importo, scadenza}. Vuota = come prima, rata unica o rate uguali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('piani_abbonamento', function (Blueprint $table) {
            $table->json('rate_scelte')->nullable()->after('rate_ogni_mesi');
        });
    }

    public function down(): void
    {
        Schema::table('piani_abbonamento', function (Blueprint $table) {
            $table->dropColumn('rate_scelte');
        });
    }
};
