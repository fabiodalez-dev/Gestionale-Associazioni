<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firma con codice dei verbali. Le firme già registrate restano con metodo
 * vuoto e si leggono «firmato su carta».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verbale_firmatari', function (Blueprint $table): void {
            $table->string('metodo', 10)->nullable();
            $table->char('impronta', 64)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('invitato_il')->nullable();
            $table->string('codice')->nullable();
            $table->timestamp('codice_scade_il')->nullable();
            $table->unsignedSmallInteger('tentativi')->default(0);
            $table->unsignedSmallInteger('codici_oggi')->default(0);
            $table->date('codici_il')->nullable();
        });
        Schema::table('documenti_verificabili', function (Blueprint $table): void {
            $table->char('impronta', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('documenti_verificabili', fn (Blueprint $table) => $table->dropColumn('impronta'));
        Schema::table('verbale_firmatari', fn (Blueprint $table) => $table->dropColumn([
            'metodo', 'impronta', 'ip', 'user_agent', 'invitato_il', 'codice', 'codice_scade_il', 'tentativi', 'codici_oggi', 'codici_il',
        ]));
    }
};
