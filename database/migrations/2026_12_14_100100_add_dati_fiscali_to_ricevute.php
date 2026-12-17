<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dati fiscali nell'istantanea della ricevuta (modalità ASD/SSD, issue #83,
 * fase 6): natura, scorporo IVA, nota per la detrazione, piede e chi ha
 * pagato (es. il genitore di un socio minorenne). Tutti vuoti nelle
 * ricevute già emesse, che si stampano come prima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->string('natura', 15)->nullable()->after('riferimento_transazione');
            $table->decimal('aliquota_iva', 5, 2)->nullable()->after('natura');
            $table->decimal('imponibile', 10, 2)->nullable()->after('aliquota_iva');
            $table->decimal('imposta', 10, 2)->nullable()->after('imponibile');
            $table->text('nota_fiscale')->nullable()->after('imposta');
            $table->text('piede')->nullable()->after('nota_fiscale');
            $table->string('pagante_nome', 200)->nullable()->after('piede');
            $table->string('pagante_codice_fiscale', 16)->nullable()->after('pagante_nome');
        });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->dropColumn(['natura', 'aliquota_iva', 'imponibile', 'imposta', 'nota_fiscale', 'piede', 'pagante_nome', 'pagante_codice_fiscale']);
        });
    }
};
