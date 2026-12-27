<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Anno scelto ammettendo a fine anno un socio direttamente per il prossimo (#286). Vuoto per tutti gli altri. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->unsignedSmallInteger('ammesso_per_anno')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->dropColumn('ammesso_per_anno');
        });
    }
};
