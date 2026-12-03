<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ricevute delle prenotazioni (issue #61): socio_id è il socio intestatario
 * al momento dell'emissione. Le aree riservate servono la ricevuta solo se
 * coincide ancora con il socio collegato all'account: se l'account passa a
 * un altro socio o viene scollegato, la ricevuta con nome e codice fiscale
 * del primo non si espone al nuovo titolare.
 *
 * Nessuna foreign key: come il resto dell'istantanea resta anche se il socio
 * viene eliminato, e un id rimasto orfano continua a non coincidere con
 * nessuno. Backfill delle ricevute delle prenotazioni già emesse con il
 * socio della stessa associazione che ha il codice fiscale o, in mancanza,
 * il numero socio stampati sulla ricevuta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->uuid('socio_id')->nullable()->after('prenotazione_id')->index();
        });

        DB::table('ricevute')
            ->whereNotNull('prenotazione_id')
            ->where(fn ($q) => $q->whereNotNull('intestatario_codice_fiscale')->orWhereNotNull('numero_socio'))
            ->orderBy('id')
            ->chunk(500, function ($ricevute): void {
                foreach ($ricevute as $ricevuta) {
                    $socioId = null;
                    if ($ricevuta->intestatario_codice_fiscale !== null) {
                        $socioId = DB::table('soci')->where('associazione_id', $ricevuta->associazione_id)
                            ->where('codice_fiscale', $ricevuta->intestatario_codice_fiscale)->value('id');
                    }
                    if ($socioId === null && $ricevuta->numero_socio !== null) {
                        $socioId = DB::table('soci')->where('associazione_id', $ricevuta->associazione_id)
                            ->where('numero_socio', $ricevuta->numero_socio)->value('id');
                    }
                    if ($socioId !== null) {
                        DB::table('ricevute')->where('id', $ricevuta->id)->update(['socio_id' => $socioId]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->dropIndex(['socio_id']);
            $table->dropColumn('socio_id');
        });
    }
};
