<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dimissioni chieste online dal socio: la cessazione la registra poi la segreteria. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('richieste_recesso', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('da_tutore')->default(false);
            $table->string('richiedente', 200)->nullable();
            $table->text('motivo')->nullable();
            // Vuota finché chi ha chiesto non apre il link ricevuto per email
            $table->dateTime('confermata_at')->nullable();
            $table->dateTime('ritirata_at')->nullable();
            $table->foreignUuid('ritirata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->dateTime('registrata_at')->nullable();
            $table->foreignUuid('cessazione_id')->nullable()->constrained('cessazioni')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('richieste_recesso');
    }
};
