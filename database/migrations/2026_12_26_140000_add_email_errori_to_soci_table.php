<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Stato dell'indirizzo email del socio, dai mancati recapiti. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->unsignedTinyInteger('email_errori')->default(0);
            $table->string('email_errore', 150)->nullable();
            $table->dateTime('email_errore_il')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->dropColumn(['email_errori', 'email_errore', 'email_errore_il']);
        });
    }
};
