<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Freno nel database contro il doppio scalo di un carnet (modalità ASD/SSD,
 * issue #83). Il check-in blocca già i carnet del socio prima di scalare;
 * chiave_scalo è la rete di sicurezza: uno scalo di una lezione o di una
 * presenza in sede porta la chiave "socio:e:evento" o "socio:p:presenza",
 * unica. Lo storno la libera (torna vuota sullo scalo stornato), così la
 * stessa lezione si può scalare di nuovo; ricariche, storni e rettifiche
 * non l'hanno mai (più valori vuoti sono ammessi).
 *
 * Gli scali esistenti non stornati ricevono la chiave; se per errore ce n'è
 * già più d'uno per la stessa lezione o presenza, la prende il primo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carnet_movimenti', function (Blueprint $table) {
            $table->string('chiave_scalo', 100)->nullable()->after('storno_di_id');
            $table->unique('chiave_scalo');
        });

        $viste = [];
        DB::table('carnet_movimenti as m')
            ->join('carnet as c', 'c.id', '=', 'm.carnet_id')
            ->where('m.tipo', 'scalo')
            ->where(fn ($q) => $q->whereNotNull('m.evento_id')->orWhereNotNull('m.presenza_sede_id'))
            ->whereNotExists(fn ($q) => $q->from('carnet_movimenti as s')->whereColumn('s.storno_di_id', 'm.id'))
            ->orderBy('m.created_at')
            ->orderBy('m.id')
            ->select(['m.id', 'm.evento_id', 'm.presenza_sede_id', 'c.socio_id'])
            ->lazy()
            ->each(function (object $riga) use (&$viste): void {
                $chiave = $riga->evento_id !== null
                    ? $riga->socio_id.':e:'.$riga->evento_id
                    : $riga->socio_id.':p:'.$riga->presenza_sede_id;
                if (isset($viste[$chiave])) {
                    return;
                }
                $viste[$chiave] = true;
                DB::table('carnet_movimenti')->where('id', $riga->id)->update(['chiave_scalo' => $chiave]);
            });
    }

    public function down(): void
    {
        Schema::table('carnet_movimenti', function (Blueprint $table) {
            $table->dropUnique(['chiave_scalo']);
            $table->dropColumn('chiave_scalo');
        });
    }
};
