<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link di accesso via email per soci e account del sito: valgono pochi
 * minuti e una volta sola. Nel database va solo l'impronta del token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('link_accesso', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Guard di accesso: socio o account
            $table->string('guard', 20);
            $table->uuid('persona_id');
            $table->char('token_hash', 64)->unique();
            // Email e password di quando è stato mandato: se cambiano il link non vale più
            $table->char('impronta', 64);
            $table->dateTime('scade_il')->index();
            $table->dateTime('usato_il')->nullable();
            $table->timestamps();
            $table->index(['guard', 'persona_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_accesso');
    }
};
