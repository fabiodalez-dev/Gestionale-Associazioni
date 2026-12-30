<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quando è partito il promemoria del termine di risposta (#375). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('protocollo', fn (Blueprint $table) => $table->timestamp('promemoria_inviato_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('protocollo', fn (Blueprint $table) => $table->dropColumn('promemoria_inviato_at'));
    }
};
