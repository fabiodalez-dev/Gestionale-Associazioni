<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Modello dell'attestato: titolo, ore, testo, firma, presenze minime
        Schema::table('eventi', function (Blueprint $table): void {
            $table->json('attestato')->nullable();
        });
        Schema::table('corsi', function (Blueprint $table): void {
            $table->json('attestato')->nullable();
        });

        Schema::create('attestati_partecipazione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('evento_id')->nullable()->constrained('eventi')->nullOnDelete();
            $table->foreignUuid('corso_id')->nullable()->constrained('corsi')->nullOnDelete();
            // Copia del modello quando è stato rilasciato: cambiarlo dopo non cambia chi ce l'ha già
            $table->string('titolo', 150);
            $table->decimal('ore', 6, 2)->nullable();
            $table->text('testo')->nullable();
            $table->string('firmatario', 150)->nullable();
            $table->string('ruolo_firmatario', 100)->nullable();
            $table->date('data_dal');
            $table->date('data_al');
            // Vero finché vale, NULL da annullato: i NULL non si contano negli indici unici
            $table->boolean('valido')->nullable()->default(true);
            $table->dateTime('annullato_il')->nullable();
            $table->dateTime('inviato_il')->nullable();
            $table->timestamps();
            $table->unique(['evento_id', 'socio_id', 'valido'], 'uniq_attestati_evento');
            $table->unique(['corso_id', 'socio_id', 'valido'], 'uniq_attestati_corso');
        });

        // Nella verifica pubblica ci va il titolo dell'attestato
        Schema::table('documenti_verificabili', function (Blueprint $table): void {
            $table->string('riferimento', 150)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('documenti_verificabili')->where('tipo', 'attestato_partecipazione')->delete();
        Schema::table('documenti_verificabili', function (Blueprint $table): void {
            $table->string('riferimento', 50)->nullable()->change();
        });
        Schema::dropIfExists('attestati_partecipazione');
        foreach (['eventi', 'corsi'] as $tabella) {
            Schema::table($tabella, fn (Blueprint $table) => $table->dropColumn('attestato'));
        }
    }
};
