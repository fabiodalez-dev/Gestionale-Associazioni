<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rimborsi forfettari dei volontari sportivi (art. 29 D.Lgs. 36/2021), accanto a quelli a piè di lista. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rimborsi_spese', function (Blueprint $table): void {
            $table->string('tipo', 20)->default('spese');
            $table->string('manifestazione', 200)->nullable();
            $table->date('data_manifestazione')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rimborsi_spese', function (Blueprint $table): void {
            $table->dropColumn(['tipo', 'manifestazione', 'data_manifestazione']);
        });
    }
};
