<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Punto di ritrovo sulla mappa (#324). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            $table->decimal('latitudine', 9, 6)->nullable();
            $table->decimal('longitudine', 9, 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            $table->dropColumn(['latitudine', 'longitudine']);
        });
    }
};
