<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contributi_cinque_per_mille', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->unsignedSmallInteger('anno_finanziario');
            $table->decimal('importo', 12, 2);
            $table->date('data_percezione');
            // Pubblicazione dell'elenco definitivo: da qui le spese sono ammesse
            $table->date('spese_dal')->nullable();
            $table->decimal('accantonamento', 12, 2)->default(0);
            $table->string('delibera')->nullable();
            $table->text('finalita_accantonamento')->nullable();
            $table->text('relazione')->nullable();
            $table->date('redatto_il')->nullable();
            $table->date('trasmesso_il')->nullable();
            $table->date('pubblicato_il')->nullable();
            $table->date('comunicato_il')->nullable();
            $table->date('accantonamento_rendicontato_il')->nullable();
            $table->timestamps();

            $table->unique(['associazione_id', 'anno_finanziario'], 'uq_cinque_per_mille_anno');
        });

        Schema::create('spese_cinque_per_mille', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('contributo_id')->constrained('contributi_cinque_per_mille')->cascadeOnDelete();
            $table->foreignUuid('movimento_id')->constrained('movimenti')->cascadeOnDelete();
            $table->string('macrovoce', 3);
            $table->decimal('importo', 12, 2);
            $table->string('descrizione')->nullable();
            $table->boolean('da_accantonamento')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spese_cinque_per_mille');
        Schema::dropIfExists('contributi_cinque_per_mille');
    }
};
