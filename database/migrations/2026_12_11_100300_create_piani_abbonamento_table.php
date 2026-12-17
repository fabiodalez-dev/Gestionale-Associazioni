<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Piani di abbonamento (modalità ASD/SSD, issue #83): 'periodo' (durata in
 * mesi o in giorni, es. la settimana di un centro estivo) o 'carnet'
 * (ingressi, con validità in giorni facoltativa). Senza corso il piano vale
 * per tutti i corsi (o per gli ingressi in sede).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('piani_abbonamento', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('corso_id')->nullable()->index();
            $table->string('nome', 150);
            // Valori ammessi: 'periodo' | 'carnet'
            $table->string('tipo', 20);
            $table->unsignedTinyInteger('durata_mesi')->nullable();
            $table->unsignedSmallInteger('ingressi')->nullable();
            $table->unsignedSmallInteger('validita_giorni')->nullable();
            $table->decimal('prezzo', 10, 2)->default(0);
            $table->boolean('attivo')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['associazione_id', 'attivo']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('corso_id')->references('id')->on('corsi')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('piani_abbonamento');
    }
};
