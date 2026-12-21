<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qualifica del socio (modalità ASD/SSD, issue #83): 'socio' (default,
 * tutti i soci esistenti), 'tesserato' (solo tesserato sportivo, atleta
 * senza diritti associativi: fuori da libro soci, assemblee, elezioni e
 * proposte) o 'socio_tesserato'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->string('qualifica', 20)->default('socio')->after('stato');
        });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->dropColumn('qualifica');
        });
    }
};
