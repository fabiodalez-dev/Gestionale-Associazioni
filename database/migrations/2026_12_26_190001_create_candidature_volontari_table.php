<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mansioni', function (Blueprint $table): void {
            // Posizione aperta sul sito: spenta finché l'associazione non la pubblica
            $table->boolean('pubblica')->default(false);
            $table->string('impegno', 200)->nullable();
            $table->string('cosa_serve', 500)->nullable();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->nullOnDelete();
        });

        Schema::create('candidature_volontari', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('mansione_id')->nullable()->constrained('mansioni')->nullOnDelete();
            // Nome della mansione: resta leggibile se la mansione si elimina
            $table->string('posizione', 100);
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->nullOnDelete();
            $table->string('nome', 100);
            $table->string('cognome', 100);
            $table->string('email', 255);
            $table->string('telefono', 30)->nullable();
            $table->date('data_nascita');
            $table->string('tutore_nome', 150)->nullable();
            $table->string('tutore_telefono', 30)->nullable();
            $table->string('tutore_email', 255)->nullable();
            $table->text('messaggio')->nullable();
            $table->string('stato', 20)->default('nuova');
            $table->text('note')->nullable();
            // Scheda del socio nata o trovata accogliendo la candidatura
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->dateTime('decisa_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'stato', 'created_at'], 'idx_candidature_vol_stato');
            $table->index(['associazione_id', 'email'], 'idx_candidature_vol_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidature_volontari');
        Schema::table('mansioni', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sede_id');
            $table->dropColumn(['pubblica', 'impegno', 'cosa_serve']);
        });
    }
};
