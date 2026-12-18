<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificato medico e firma tracciata a schermo nel modulo di iscrizione
 * del sito (issue #104). I file stanno sul disco privato local, in
 * iscrizioni/{associazione}/{cartella casuale}; qui restano percorsi e dati
 * di contorno.
 *
 * - richieste_iscrizione: il certificato resta legato alla richiesta finché
 *   la segreteria non lo registra tra i documenti del socio (all'approvazione,
 *   o con il pulsante dello storico nella modalità diretta): allora
 *   certificato_percorso torna null e certificato_documento_id punta al
 *   documento creato. La firma resta con la richiesta.
 * - iscrizioni_da_confermare: per gli ospiti i file restano parcheggiati fino
 *   alla conferma dell'email. Testo cifrato con la APP_KEY come dati_form
 *   (cast encrypted:array), non una colonna json.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('richieste_iscrizione', function (Blueprint $table) {
            $table->string('certificato_percorso', 255)->nullable()->after('referral_codice');
            $table->string('certificato_nome_file', 255)->nullable()->after('certificato_percorso');
            $table->string('certificato_tipo', 100)->nullable()->after('certificato_nome_file');
            $table->date('certificato_scadenza')->nullable()->after('certificato_tipo');
            $table->uuid('certificato_documento_id')->nullable()->after('certificato_scadenza');
            $table->string('firma_percorso', 255)->nullable()->after('certificato_documento_id');
            $table->dateTime('firmata_at')->nullable()->after('firma_percorso');
        });

        Schema::table('iscrizioni_da_confermare', function (Blueprint $table) {
            $table->text('allegati')->nullable()->after('dati_form');
        });
    }

    public function down(): void
    {
        Schema::table('richieste_iscrizione', function (Blueprint $table) {
            $table->dropColumn([
                'certificato_percorso',
                'certificato_nome_file',
                'certificato_tipo',
                'certificato_scadenza',
                'certificato_documento_id',
                'firma_percorso',
                'firmata_at',
            ]);
        });

        Schema::table('iscrizioni_da_confermare', function (Blueprint $table) {
            $table->dropColumn('allegati');
        });
    }
};
