<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Scheda socio di un operatore (#411): dal pannello passa all'area soci senza un secondo accesso. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            // Unico da solo: una scheda è di una persona sola, in qualunque associazione
            $table->foreignUuid('socio_id')->nullable()->unique()->constrained('soci')->nullOnDelete();
            // Password ed email della scheda quando è stata collegata: se cambiano il collegamento non vale più
            $table->string('socio_impronta', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('socio_id');
            $table->dropColumn('socio_impronta');
        });
    }
};
