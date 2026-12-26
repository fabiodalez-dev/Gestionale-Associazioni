<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sessioni_staff', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Della persona, non dell'associazione: il super admin non ne ha una
            $table->foreignUuid('utente_id')->constrained('utenti')->cascadeOnDelete();
            // Impronta del cookie che riconosce il browser
            $table->string('dispositivo', 64);
            $table->string('descrizione', 100);
            $table->string('ip', 45)->nullable();
            $table->boolean('ricordami')->default(false);
            $table->dateTime('ultimo_uso_at');
            $table->dateTime('chiusa_il')->nullable();
            $table->timestamps();
            $table->index(['utente_id', 'dispositivo'], 'idx_sessioni_staff_dispositivo');
            $table->index('ultimo_uso_at', 'idx_sessioni_staff_uso');
        });

        Schema::table('utenti', function (Blueprint $table): void {
            // Da quando l'obbligo del doppio fattore riguarda questa persona
            $table->dateTime('obbligo_2fa_dal')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->dropColumn('obbligo_2fa_dal');
        });
        Schema::dropIfExists('sessioni_staff');
    }
};
