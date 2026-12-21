<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bilancio sociale (issue #15): immagini scelte per sezione dalla galleria
 * degli eventi dell'anno, come {sezione: [id dei media]}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bilanci_sociali', function (Blueprint $table) {
            $table->json('immagini')->nullable()->after('testi');
        });
    }

    public function down(): void
    {
        Schema::table('bilanci_sociali', function (Blueprint $table) {
            $table->dropColumn('immagini');
        });
    }
};
