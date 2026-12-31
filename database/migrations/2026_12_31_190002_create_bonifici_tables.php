<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bonifici in uscita da caricare in banca con un file solo (#407). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distinte_bonifici', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('conto_id')->nullable()->constrained('conti')->nullOnDelete();
            // IBAN del conto quando la distinta è nata
            $table->string('iban', 34);
            $table->date('esecuzione_il');
            $table->string('messaggio', 35);
            $table->decimal('totale', 12, 2);
            $table->date('eseguita_il')->nullable();
            $table->timestamps();
        });

        Schema::create('bonifici', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('distinta_id')->constrained('distinte_bonifici')->cascadeOnDelete();
            // Rimborso di un volontario o fattura di un fornitore
            $table->nullableUuidMorphs('documento');
            $table->string('beneficiario', 200)->nullable();
            // Cifrato
            $table->text('iban')->nullable();
            $table->decimal('importo', 12, 2);
            $table->string('causale', 140);
            $table->string('esito', 20)->default('in_corso');
            $table->timestamps();
        });

        Schema::table('righe_banca', function (Blueprint $table): void {
            $table->foreignUuid('distinta_bonifici_id')->nullable()->constrained('distinte_bonifici')->nullOnDelete();
            // Identificativo scritto da noi nel file dei bonifici, se la banca lo riporta
            $table->string('riferimento', 35)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('righe_banca', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('distinta_bonifici_id');
            $table->dropColumn('riferimento');
        });
        Schema::dropIfExists('bonifici');
        Schema::dropIfExists('distinte_bonifici');
    }
};
