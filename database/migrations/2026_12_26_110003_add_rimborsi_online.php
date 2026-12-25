<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rimborsi degli eventi chiesti a Stripe, PayPal o Satispay: spenti finché l'associazione non li accende. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateway_settings', function (Blueprint $table): void {
            $table->boolean('rimborsi_online')->default(false);
        });
        Schema::table('rimborsi_prenotazioni', function (Blueprint $table): void {
            $table->string('online_stato', 15)->nullable();
            $table->string('online_id', 100)->nullable();
            // Chiave di idempotenza: la stessa finché non si sa com'è finita
            $table->uuid('online_chiave')->nullable();
            $table->dateTime('online_avviato_at')->nullable();
            // Da quando il gateway non dà una risposta certa
            $table->dateTime('online_illeggibile_dal')->nullable();
            $table->string('online_messaggio', 255)->nullable();
            $table->index('online_stato');
        });
    }

    public function down(): void
    {
        Schema::table('rimborsi_prenotazioni', function (Blueprint $table): void {
            $table->dropIndex(['online_stato']);
        });
        Schema::table('rimborsi_prenotazioni', function (Blueprint $table): void {
            $table->dropColumn(['online_stato', 'online_id', 'online_chiave', 'online_avviato_at', 'online_illeggibile_dal', 'online_messaggio']);
        });
        Schema::table('payment_gateway_settings', function (Blueprint $table): void {
            $table->dropColumn('rimborsi_online');
        });
    }
};
