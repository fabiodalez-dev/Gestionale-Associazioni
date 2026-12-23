<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webhook in uscita: indirizzi da avvisare e consegne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_uscita', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->string('url', 500);
            $table->text('segreto');
            $table->json('eventi');
            $table->boolean('attivo')->default(true);
            $table->timestamps();
        });

        Schema::create('webhook_consegne', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('webhook_id')->constrained('webhook_uscita')->cascadeOnDelete();
            $table->string('evento', 50);
            $table->longText('contenuto');
            $table->string('stato', 20)->default('in_attesa');
            $table->unsignedSmallInteger('tentativi')->default(0);
            $table->unsignedSmallInteger('codice_http')->nullable();
            $table->string('errore')->nullable();
            $table->timestamps();
            $table->index(['webhook_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_consegne');
        Schema::dropIfExists('webhook_uscita');
    }
};
