<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Turni che confermano solo chi è già nel registro dei volontari (#422). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('turni', function (Blueprint $table): void {
            $table->boolean('richiede_registro_volontari')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('turni', function (Blueprint $table): void {
            $table->dropColumn('richiede_registro_volontari');
        });
    }
};
