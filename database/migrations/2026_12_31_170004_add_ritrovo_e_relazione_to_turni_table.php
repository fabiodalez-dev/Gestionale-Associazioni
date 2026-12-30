<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Punto di ritrovo dei turni sul territorio e relazione a fine turno (#422). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('turni', function (Blueprint $table): void {
            $table->string('luogo', 200)->nullable();
            $table->decimal('latitudine', 9, 6)->nullable();
            $table->decimal('longitudine', 9, 6)->nullable();
            // Cresce quando cambia ciò che si vede su un calendario
            $table->unsignedInteger('revisione')->default(0);
            $table->text('esito_sopralluogo')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('turni', function (Blueprint $table): void {
            $table->dropColumn(['luogo', 'latitudine', 'longitudine', 'revisione', 'esito_sopralluogo']);
        });
    }
};
