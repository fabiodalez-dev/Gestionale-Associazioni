<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Termine per rispondere, collegamenti e identificativo della PEC nel protocollo (#320). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('protocollo', function (Blueprint $table): void {
            $table->foreignUuid('precedente_id')->nullable()->constrained('protocollo')->nullOnDelete();
            $table->foreignUuid('progetto_id')->nullable()->constrained('progetti')->nullOnDelete();
            $table->date('scadenza_il')->nullable();
            $table->dateTime('evasa_il')->nullable();
            $table->string('identificativo_messaggio')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('protocollo', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('precedente_id');
            $table->dropConstrainedForeignId('progetto_id');
            $table->dropColumn(['scadenza_il', 'evasa_il', 'identificativo_messaggio']);
        });
    }
};
