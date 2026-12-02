<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token dei feed iCalendar personali (issue #38): l'URL segreto
 * /calendario/{token}.ics che un socio o un utente dello staff aggiunge
 * a Google Calendar / Apple Calendar / Outlook.
 *
 * Si salva solo lo sha256 del token: il token in chiaro si mostra una
 * volta sola alla generazione (come le chiavi API). Chi lo perde lo
 * rigenera, e il vecchio smette subito di funzionare (revoked_at).
 * Il proprietario è polimorfico: Utente (staff) o Socio (area soci).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendario_feed_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuidMorphs('proprietario');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();

            $table->index(['associazione_id', 'proprietario_type', 'proprietario_id'], 'calendario_feed_tokens_proprietario_idx');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendario_feed_tokens');
    }
};
