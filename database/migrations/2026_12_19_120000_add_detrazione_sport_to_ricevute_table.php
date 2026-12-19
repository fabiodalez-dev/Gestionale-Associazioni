<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dicitura per la detrazione delle spese sportive dei ragazzi da 5 a 18 anni
 * (art. 15, comma 1, lettera i-quinquies del TUIR; issue #113, parte della #83).
 *
 * - soci.tutore_codice_fiscale: codice fiscale del genitore o tutore, che è
 *   chi paga per il ragazzo e va indicato sulla ricevuta (DM 28/03/2007);
 * - ricevute: istantanea della dicitura (praticante, chi paga, attività
 *   sportiva e testo stampato), come i campi intestatario_* della #20.
 *
 * Colonne nullable e detrazione_sport falso per default: le ricevute già
 * emesse non cambiano.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const COLONNE_RICEVUTE = [
        'detrazione_sport',
        'praticante_nome',
        'praticante_data_nascita',
        'praticante_codice_fiscale',
        'pagante_nome',
        'pagante_codice_fiscale',
        'attivita_sportiva',
        'detrazione_testo',
    ];

    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table) {
            $table->string('tutore_codice_fiscale', 16)->nullable()->after('tutore_email');
        });

        Schema::table('ricevute', function (Blueprint $table) {
            // Vero se all'emissione la dicitura era attiva e il socio nella fascia d'età
            $table->boolean('detrazione_sport')->default(false)->after('riferimento_transazione');
            $table->string('praticante_nome', 201)->nullable()->after('detrazione_sport');
            $table->date('praticante_data_nascita')->nullable()->after('praticante_nome');
            $table->string('praticante_codice_fiscale', 16)->nullable()->after('praticante_data_nascita');
            $table->string('pagante_nome', 201)->nullable()->after('praticante_codice_fiscale');
            $table->string('pagante_codice_fiscale', 16)->nullable()->after('pagante_nome');
            $table->string('attivita_sportiva')->nullable()->after('pagante_codice_fiscale');
            // Testo stampato, salvato quando i dati sono completi; null finché manca un codice fiscale
            $table->text('detrazione_testo')->nullable()->after('attivita_sportiva');
        });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->dropColumn(self::COLONNE_RICEVUTE);
        });

        Schema::table('soci', function (Blueprint $table) {
            $table->dropColumn('tutore_codice_fiscale');
        });
    }
};
