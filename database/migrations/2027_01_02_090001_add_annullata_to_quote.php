<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Una quota si può annullare e ripristinare, invece di eliminarla (#404). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote', function (Blueprint $table): void {
            $table->dateTime('annullata_at')->nullable();
            $table->uuid('annullata_da')->nullable();
            $table->string('motivo_annullamento')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quote', fn (Blueprint $table) => $table->dropColumn(['annullata_at', 'annullata_da', 'motivo_annullamento']));
    }
};
