<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comunicazioni_programmate', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->string('oggetto', 500);
            // Comunicazione: testo con i segnaposto ancora da sostituire. Newsletter: solo gli annunci scelti
            $table->text('corpo_html')->nullable();
            $table->json('annunci_ids')->nullable();
            $table->string('recipient_type', 20)->default('all');
            $table->uuid('recipient_filter_id')->nullable();
            // Sedi di chi ha programmato, se vede solo quelle: il comando non ha un utente collegato
            $table->json('sedi_ids')->nullable();
            $table->dateTime('invia_dal');
            $table->string('stato', 20)->default('programmata');
            $table->string('motivo')->nullable();
            $table->uuid('batch_id')->nullable();
            $table->unsignedInteger('destinatari')->nullable();
            $table->dateTime('accodata_il')->nullable();
            $table->foreignUuid('creata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
            $table->index(['stato', 'invia_dal'], 'idx_programmate_stato_data');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comunicazioni_programmate');
    }
};
