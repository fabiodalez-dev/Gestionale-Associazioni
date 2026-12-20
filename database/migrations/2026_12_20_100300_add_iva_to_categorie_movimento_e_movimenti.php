<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IVA della prima nota (modalità ASD/SSD, issue #83): completa la natura
 * fiscale della fase 6 (colonne `natura` già presenti) senza duplicarla.
 *
 * - categorie_movimento: aliquota IVA (vuota = quella predefinita delle
 *   impostazioni fiscali), codice "Natura" di esenzione della fattura
 *   elettronica con l'aliquota 0 e percentuale di IVA detraibile per le
 *   uscite (100 di default).
 * - movimenti: istantanea dello scorporo al salvataggio (IvaMovimento):
 *   aliquota o codice, imponibile, imposta e imposta detraibile. importo
 *   resta il lordo. Tutto vuoto per i movimenti istituzionali, per quelli
 *   già registrati e con la modalità o l'IVA spente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categorie_movimento', function (Blueprint $table) {
            $table->decimal('aliquota_iva', 5, 2)->nullable()->after('natura');
            $table->string('natura_iva', 10)->nullable()->after('aliquota_iva');
            $table->unsignedTinyInteger('detraibilita_iva')->default(100)->after('natura_iva');
        });

        Schema::table('movimenti', function (Blueprint $table) {
            $table->decimal('aliquota_iva', 5, 2)->nullable()->after('natura');
            $table->string('natura_iva', 10)->nullable()->after('aliquota_iva');
            $table->decimal('imponibile', 10, 2)->nullable()->after('natura_iva');
            $table->decimal('imposta', 10, 2)->nullable()->after('imponibile');
            $table->decimal('imposta_detraibile', 10, 2)->nullable()->after('imposta');
        });
    }

    public function down(): void
    {
        Schema::table('movimenti', function (Blueprint $table) {
            $table->dropColumn(['aliquota_iva', 'natura_iva', 'imponibile', 'imposta', 'imposta_detraibile']);
        });

        Schema::table('categorie_movimento', function (Blueprint $table) {
            $table->dropColumn(['aliquota_iva', 'natura_iva', 'detraibilita_iva']);
        });
    }
};
