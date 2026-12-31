<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Difficoltà, equipaggiamento e accessibilità delle uscite (#424). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            $table->json('scheda_uscita')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            $table->dropColumn('scheda_uscita');
        });
    }
};
