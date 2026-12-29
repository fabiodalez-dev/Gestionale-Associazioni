<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Collegamento alla videoconferenza, solo per i convocati (#321). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('riunioni', function (Blueprint $table): void {
            $table->string('url_remoto', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('riunioni', function (Blueprint $table): void {
            $table->dropColumn('url_remoto');
        });
    }
};
