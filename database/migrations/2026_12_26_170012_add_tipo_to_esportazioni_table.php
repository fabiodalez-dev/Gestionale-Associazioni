<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Gli archivi in coda sono di due tipi: tutti i dati, o il fascicolo di un esercizio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('esportazioni', function (Blueprint $table): void {
            $table->string('tipo', 15)->default('completa');
            $table->unsignedSmallInteger('anno')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('esportazioni', function (Blueprint $table): void {
            $table->dropColumn(['tipo', 'anno']);
        });
    }
};
