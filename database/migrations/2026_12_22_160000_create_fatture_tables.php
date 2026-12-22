<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fatture emesse in formato elettronico e fatture dei fornitori.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contatti_esterni', function (Blueprint $table): void {
            $table->string('partita_iva', 28)->nullable()->after('telefono');
            $table->string('codice_fiscale', 16)->nullable()->after('partita_iva');
            $table->string('indirizzo', 60)->nullable()->after('codice_fiscale');
            $table->string('cap', 5)->nullable()->after('indirizzo');
            $table->string('comune', 60)->nullable()->after('cap');
            $table->string('provincia', 2)->nullable()->after('comune');
            $table->string('nazione', 2)->default('IT')->after('provincia');
            $table->string('codice_destinatario', 7)->nullable()->after('nazione');
            $table->string('pec')->nullable()->after('codice_destinatario');
            $table->string('iban', 34)->nullable()->after('pec');
        });

        Schema::create('fatture_emesse', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('contatto_esterno_id')->nullable()->constrained('contatti_esterni')->nullOnDelete();
            $table->foreignUuid('fattura_collegata_id')->nullable()->constrained('fatture_emesse')->nullOnDelete();
            $table->string('tipo', 4)->default('TD01');
            $table->string('stato', 10)->default('bozza');
            $table->unsignedSmallInteger('anno')->nullable();
            $table->unsignedInteger('numero')->nullable();
            $table->unsignedInteger('progressivo_invio')->nullable();
            $table->date('data');
            $table->date('scadenza')->nullable();
            $table->string('causale', 200)->nullable();
            $table->json('cliente')->nullable();
            $table->json('righe');
            $table->decimal('aliquota_iva', 5, 2);
            $table->string('natura_iva', 5)->nullable();
            $table->string('riferimento_normativo', 100)->nullable();
            $table->string('esigibilita', 1)->default('I');
            $table->boolean('bollo')->default(false);
            $table->decimal('imponibile', 12, 2)->default(0);
            $table->decimal('imposta', 12, 2)->default(0);
            $table->decimal('totale', 12, 2)->default(0);
            $table->longText('xml')->nullable();
            $table->date('incassata_il')->nullable();
            // Nota di credito su una fattura non ancora incassata: la riduce, senza movimenti
            $table->boolean('compensata')->default(false);
            $table->timestamps();
            $table->unique(['associazione_id', 'anno', 'numero'], 'uq_fatture_emesse_numero');
        });

        Schema::create('fatture_ricevute', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('contatto_esterno_id')->nullable()->constrained('contatti_esterni')->nullOnDelete();
            $table->foreignUuid('categoria_id')->nullable()->constrained('categorie_movimento')->nullOnDelete();
            $table->string('tipo', 4)->default('TD01');
            $table->string('fornitore', 200);
            $table->string('numero', 50);
            $table->date('data');
            $table->date('scadenza')->nullable();
            $table->string('descrizione')->nullable();
            $table->decimal('aliquota_iva', 5, 2)->nullable();
            $table->decimal('imposta', 12, 2)->default(0);
            $table->decimal('totale', 12, 2);
            $table->decimal('ritenuta', 12, 2)->default(0);
            $table->date('pagata_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'scadenza']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fatture_ricevute');
        Schema::dropIfExists('fatture_emesse');
        Schema::table('contatti_esterni', function (Blueprint $table): void {
            $table->dropColumn(['partita_iva', 'codice_fiscale', 'indirizzo', 'cap', 'comune', 'provincia', 'nazione', 'codice_destinatario', 'pec', 'iban']);
        });
    }
};
