<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lingua in cui il socio riceve le email automatiche e traduzioni dei modelli
 * scritte dall'associazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', fn (Blueprint $table) => $table->string('lingua', 2)->nullable());
        Schema::table('email_templates', fn (Blueprint $table) => $table->json('traduzioni')->nullable());
    }

    public function down(): void
    {
        Schema::table('email_templates', fn (Blueprint $table) => $table->dropColumn('traduzioni'));
        Schema::table('soci', fn (Blueprint $table) => $table->dropColumn('lingua'));
    }
};
