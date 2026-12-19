<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Forma dell'ente (#116, parte della #83): la scelta ETS/ASD/SSD vive nella
 * tabella settings (EnteSettings, gruppo "ente"), nessuna colonna nuova.
 * Senza riga la forma è quella predefinita (ETS, APS, ODV o altro ente), che
 * nasconde i moduli sportivi.
 *
 * Chi aggiorna e usa già una funzione sportiva diventa ASD, così non perde
 * menu né controlli: righe in carnet, istruttori o tesseramenti_sportivi,
 * soci con un tipo di adesione diverso da "socio", eventi che richiedono un
 * carnet, controllo dei certificati medici al check-in attivo. Una forma già
 * salvata non si tocca. Le nuove associazioni partono con la predefinita.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = collect()
            ->merge(DB::table('carnet')->distinct()->pluck('associazione_id'))
            ->merge(DB::table('istruttori')->distinct()->pluck('associazione_id'))
            ->merge(DB::table('tesseramenti_sportivi')->distinct()->pluck('associazione_id'))
            ->merge(DB::table('soci')->where('tipo_adesione', '!=', 'socio')->distinct()->pluck('associazione_id'))
            ->merge(DB::table('eventi')->where('richiede_carnet', true)->distinct()->pluck('associazione_id'))
            ->merge(DB::table('settings')
                ->whereNotNull('associazione_id')
                ->where('group', 'certificati_medici')
                ->where('name', 'obbligatorio_checkin')
                ->get(['associazione_id', 'payload'])
                ->filter(fn (object $riga) => json_decode((string) $riga->payload) === true)
                ->pluck('associazione_id'))
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique();

        if ($ids->isEmpty()) {
            return;
        }

        $giaImpostate = DB::table('settings')
            ->where('group', 'ente')
            ->where('name', 'forma')
            ->whereIn('associazione_id', $ids->all())
            ->pluck('associazione_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $esistenti = DB::table('associazioni')->whereIn('id', $ids->all())->pluck('id')->map(fn ($id) => (string) $id)->all();
        $adesso = now();

        $righe = $ids
            ->intersect($esistenti)
            ->diff($giaImpostate)
            ->map(fn (string $id) => [
                'associazione_id' => $id,
                'group' => 'ente',
                'name' => 'forma',
                'locked' => false,
                'payload' => json_encode('asd'),
                'created_at' => $adesso,
                'updated_at' => $adesso,
            ])
            ->values();

        foreach ($righe->chunk(500) as $blocco) {
            DB::table('settings')->insert($blocco->all());
        }
    }

    /** Le righe restano: tolte, le associazioni sportive perderebbero i menu. */
    public function down(): void {}
};
