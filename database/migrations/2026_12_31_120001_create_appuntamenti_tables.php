<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Appuntamenti con la segreteria: quando riceve e chi ha prenotato. Orari italiani, senza fuso. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fasce_appuntamento', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->cascadeOnDelete();
            $table->unsignedTinyInteger('giorno');
            $table->string('dalle', 5);
            $table->string('alle', 5);
            $table->unsignedSmallInteger('durata');
            $table->timestamps();
        });
        Schema::create('appuntamenti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->nullOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('da_tutore')->default(false);
            $table->dateTime('inizio');
            $table->dateTime('fine');
            $table->string('motivo', 500)->nullable();
            $table->dateTime('disdetto_il')->nullable();
            $table->string('messaggio', 500)->nullable();
            $table->dateTime('promemoria_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'inizio'], 'idx_appuntamenti_inizio');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appuntamenti');
        Schema::dropIfExists('fasce_appuntamento');
    }
};
