<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Preavviso di decadenza per morosità: quando è partito e fino a quando si può pagare. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote', function (Blueprint $table): void {
            $table->date('preavviso_decadenza_il')->nullable();
            $table->date('preavviso_decadenza_entro')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quote', function (Blueprint $table): void {
            $table->dropColumn(['preavviso_decadenza_il', 'preavviso_decadenza_entro']);
        });
    }
};
