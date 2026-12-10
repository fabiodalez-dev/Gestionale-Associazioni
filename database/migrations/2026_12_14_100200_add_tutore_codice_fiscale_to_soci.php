<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Codice fiscale del tutore di un socio minorenne (issue #83, fase 6): serve
 * come dato di chi paga nelle ricevute.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->string('tutore_codice_fiscale', 16)->nullable()->after('tutore_email');
        });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->dropColumn('tutore_codice_fiscale');
        });
    }
};
