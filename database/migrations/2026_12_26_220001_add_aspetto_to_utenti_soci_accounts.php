<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Misura del testo, contrasto e link sottolineati scelti dalla persona. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['utenti', 'soci', 'accounts'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table): void {
                // null = mai scelto, vuoto = normale
                $table->string('aspetto', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['utenti', 'soci', 'accounts'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table): void {
                $table->dropColumn('aspetto');
            });
        }
    }
};
