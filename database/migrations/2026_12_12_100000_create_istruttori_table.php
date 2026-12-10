<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Istruttori e allenatori (modalità ASD/SSD, issue #83, fase 4). Il
 * collegamento al socio è facoltativo e sopravvive alla sua eliminazione:
 * i compensi già liquidati restano dell'istruttore. tariffa_oraria vale
 * per ora (compenso orario) o per lezione (compenso fisso a lezione).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('istruttori', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('socio_id')->nullable()->index();
            $table->string('nome', 100);
            $table->string('cognome', 100);
            $table->string('codice_fiscale', 16)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->string('qualifica', 150)->nullable();
            // Valori ammessi: vedi Istruttore::TIPI_RAPPORTO
            $table->string('tipo_rapporto', 30)->default('collaborazione');
            // Valori ammessi: 'orario' | 'percentuale' | 'fisso_lezione' | 'nessuno'
            $table->string('tipo_compenso', 20)->default('orario');
            $table->decimal('tariffa_oraria', 8, 2)->nullable();
            $table->decimal('percentuale', 5, 2)->nullable();
            $table->boolean('attivo')->default(true);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['associazione_id', 'attivo']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('istruttori');
    }
};
