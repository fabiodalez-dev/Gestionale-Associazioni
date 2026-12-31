<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chi avvisare in caso di emergenza, per ogni partecipante (#410). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prenotazione_partecipanti', function (Blueprint $table): void {
            $table->string('emergenza_nome', 100)->nullable();
            $table->string('emergenza_telefono', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('prenotazione_partecipanti', function (Blueprint $table): void {
            $table->dropColumn(['emergenza_nome', 'emergenza_telefono']);
        });
    }
};
