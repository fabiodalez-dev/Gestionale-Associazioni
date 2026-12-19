<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attività istituzionali e commerciali (issue #114, parte della #83).
 *
 * - categorie_movimento: natura (istituzionale o commerciale), aliquota IVA
 *   o codice di esenzione (CategoriaMovimento::NATURE_IVA) e percentuale di
 *   IVA detraibile per le uscite. Le categorie esistenti restano
 *   istituzionali, senza IVA.
 * - movimenti: istantanea dei dati fiscali al momento del salvataggio
 *   (DatiFiscaliMovimento): natura, aliquota o codice, imponibile, imposta e
 *   IVA detraibile. importo resta il lordo. I movimenti esistenti restano
 *   istituzionali con i campi IVA a null.
 *
 * Le colonne nuove hanno un default o sono nullable, così l'allineamento
 * dello schema (app:allinea-schema) le aggiunge anche a tabelle piene.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categorie_movimento', function (Blueprint $table) {
            // Valori ammessi: vedi CategoriaMovimento::NATURE ('istituzionale'|'commerciale')
            $table->string('natura', 20)->default('istituzionale')->after('tipo');
            $table->decimal('aliquota_iva', 5, 2)->nullable()->after('natura');
            // Codice di esenzione o non imponibilità (fattura elettronica), solo con aliquota 0
            $table->string('natura_iva', 10)->nullable()->after('aliquota_iva');
            // Quota dell'IVA sugli acquisti che si può detrarre (0-100), solo per le uscite
            $table->unsignedTinyInteger('detraibilita_iva')->default(100)->after('natura_iva');
        });

        Schema::table('movimenti', function (Blueprint $table) {
            $table->string('natura', 20)->default('istituzionale')->after('importo');
            $table->decimal('aliquota_iva', 5, 2)->nullable()->after('natura');
            $table->string('natura_iva', 10)->nullable()->after('aliquota_iva');
            $table->decimal('imponibile', 10, 2)->nullable()->after('natura_iva');
            $table->decimal('iva', 10, 2)->nullable()->after('imponibile');
            $table->decimal('iva_detraibile', 10, 2)->nullable()->after('iva');

            $table->index(['associazione_id', 'natura', 'data'], 'idx_movimenti_assoc_natura_data');
        });
    }

    public function down(): void
    {
        Schema::table('movimenti', function (Blueprint $table) {
            $table->dropIndex('idx_movimenti_assoc_natura_data');
            $table->dropColumn(['natura', 'aliquota_iva', 'natura_iva', 'imponibile', 'iva', 'iva_detraibile']);
        });

        Schema::table('categorie_movimento', function (Blueprint $table) {
            $table->dropColumn(['natura', 'aliquota_iva', 'natura_iva', 'detraibilita_iva']);
        });
    }
};
