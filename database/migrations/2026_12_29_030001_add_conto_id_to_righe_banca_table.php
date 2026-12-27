<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Conto a cui appartiene la riga dell'estratto (#290); le righe già importate restano senza. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('righe_banca', function (Blueprint $table): void {
            $table->foreignUuid('conto_id')->nullable()->constrained('conti')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('righe_banca', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('conto_id');
        });
    }
};
