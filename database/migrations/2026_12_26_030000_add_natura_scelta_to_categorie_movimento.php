<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ogni categoria nasce istituzionale: così si distingue chi l'ha scelto da chi non ha mai guardato
        Schema::table('categorie_movimento', function (Blueprint $table): void {
            $table->boolean('natura_scelta')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('categorie_movimento', fn (Blueprint $table) => $table->dropColumn('natura_scelta'));
    }
};
