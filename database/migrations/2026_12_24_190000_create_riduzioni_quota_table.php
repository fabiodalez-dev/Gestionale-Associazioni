<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Riduzioni delle quote e codici sconto; ogni quota ricorda l'importo pieno e il motivo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('riduzioni_quota', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->string('tipo', 20);
            $table->string('ambito', 20)->default('associativa');
            // nucleo: dal_membro; eta: eta_min, eta_max; ingresso: dal_mese
            $table->json('parametri');
            $table->decimal('percentuale', 5, 2)->nullable();
            $table->decimal('importo', 10, 2)->nullable();
            $table->boolean('cumulabile')->default(false);
            $table->string('codice', 30)->nullable();
            $table->unsignedInteger('usi_massimi')->nullable();
            $table->date('dal')->nullable();
            $table->date('al')->nullable();
            $table->boolean('attiva')->default(true);
            $table->timestamps();
            $table->unique(['associazione_id', 'codice'], 'riduzioni_quota_codice_unique');
        });

        Schema::table('quote', function (Blueprint $table): void {
            $table->decimal('importo_pieno', 10, 2)->nullable();
            $table->foreignUuid('riduzione_id')->nullable()->constrained('riduzioni_quota')->nullOnDelete();
            $table->string('riduzione_motivo', 255)->nullable();
            // Falso quando l'importo l'ha deciso una persona: un codice non richiama le regole
            $table->boolean('riduzioni_automatiche')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('quote', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('riduzione_id');
            $table->dropColumn(['importo_pieno', 'riduzione_motivo', 'riduzioni_automatiche']);
        });
        Schema::dropIfExists('riduzioni_quota');
    }
};
