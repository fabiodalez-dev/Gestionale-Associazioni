<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corsi e centri estivi (modalità ASD/SSD, issue #83). Le lezioni sono
 * eventi con corso_id (migration successiva); stagione è l'anno in cui
 * comincia, come le tessere (vedi AnnoSociale).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corsi', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('sede_id')->nullable()->index();
            $table->string('nome', 150);
            $table->text('descrizione')->nullable();
            // Valori ammessi: 'corso' | 'centro_estivo'
            $table->string('tipo', 20)->default('corso');
            $table->string('disciplina', 100)->nullable();
            $table->integer('stagione')->nullable();
            $table->date('data_inizio')->nullable();
            $table->date('data_fine')->nullable();
            $table->unsignedInteger('capienza')->nullable();
            $table->unsignedTinyInteger('eta_min')->nullable();
            $table->unsignedTinyInteger('eta_max')->nullable();
            // Valori ammessi: 'nessuno' | 'non_agonistico' | 'agonistico'
            $table->string('certificato_richiesto', 20)->default('nessuno');
            // Valori ammessi: 'bozza' | 'attivo' | 'archiviato'
            $table->string('stato', 20)->default('bozza');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['associazione_id', 'stato']);
            $table->index(['associazione_id', 'stagione']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('sede_id')->references('id')->on('sedi')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corsi');
    }
};
