<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Documento letto o accettato con il consenso (#212): nome e impronta del file, che restano anche se il documento viene eliminato. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consensi', function (Blueprint $table): void {
            $table->string('documento_nome')->nullable();
            $table->char('documento_impronta', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('consensi', function (Blueprint $table): void {
            $table->dropColumn(['documento_nome', 'documento_impronta']);
        });
    }
};
