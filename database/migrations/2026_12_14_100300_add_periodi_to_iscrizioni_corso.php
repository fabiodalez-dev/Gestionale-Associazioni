<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Periodi chiesti all'iscrizione a un corso (issue #83): chi va in lista
 * d'attesa li conserva, e alla promozione quota e copertura partono dal
 * giorno della promozione per lo stesso numero di periodi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iscrizioni_corso', function (Blueprint $table) {
            $table->unsignedSmallInteger('periodi')->default(1)->after('data_fine');
        });
    }

    public function down(): void
    {
        Schema::table('iscrizioni_corso', function (Blueprint $table) {
            $table->dropColumn('periodi');
        });
    }
};
