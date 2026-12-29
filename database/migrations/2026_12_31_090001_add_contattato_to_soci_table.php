<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chi non si vede da un po': quando è stato contattato l'ultima volta, e da chi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->dateTime('contattato_il')->nullable();
            $table->string('contattato_da', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('soci', fn (Blueprint $table) => $table->dropColumn(['contattato_il', 'contattato_da']));
    }
};
