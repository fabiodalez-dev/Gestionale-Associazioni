<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Voce dei modelli ministeriali D ed E (App\Support\VociRendiconto).
        // Vuota = ancora da classificare.
        Schema::table('categorie_movimento', function (Blueprint $table): void {
            $table->string('voce_rendiconto', 10)->nullable();
        });

        // Disponibilità al 31 dicembre: la prima nota registra i movimenti,
        // non i saldi di cassa e banca
        Schema::create('rendiconti_cassa', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->unsignedSmallInteger('anno');
            $table->decimal('saldo_cassa', 12, 2)->nullable();
            $table->decimal('saldo_banca', 12, 2)->nullable();
            $table->text('annotazioni')->nullable();
            $table->timestamps();

            $table->unique(['associazione_id', 'anno'], 'uq_rendiconti_cassa_anno');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rendiconti_cassa');

        Schema::table('categorie_movimento', function (Blueprint $table): void {
            $table->dropColumn('voce_rendiconto');
        });
    }
};
