<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rimborsi registrati dalla segreteria, con la dichiarazione sul modulo firmato (#287). Quelli di prima vengono tutti dall'area soci. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rimborsi_spese', function (Blueprint $table): void {
            $table->boolean('su_carta')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('rimborsi_spese', function (Blueprint $table): void {
            $table->dropColumn('su_carta');
        });
    }
};
