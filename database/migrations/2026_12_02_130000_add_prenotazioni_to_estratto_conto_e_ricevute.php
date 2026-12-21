<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Estratto conto del socio (issue #61), seconda parte: prenotazioni a
 * pagamento degli eventi.
 *
 * - ricevute: prenotazione_id (una ricevuta per prenotazione pagata, stessa
 *   numerazione per associazione e anno delle quote), quota_id diventa
 *   nullable. Se la prenotazione viene cancellata la ricevuta numerata resta
 *   (nullOnDelete) con la sua istantanea.
 * - backfill delle righe per le prenotazioni esistenti con importo > 0 il
 *   cui account è collegato a un socio della stessa associazione: addebito
 *   se è in attesa di pagamento o confermata, pagamento se risulta pagata.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->uuid('quota_id')->nullable()->change();
            $table->uuid('prenotazione_id')->nullable()->unique()->after('quota_id');
            $table->foreign('prenotazione_id')->references('id')->on('prenotazioni')->nullOnDelete();
        });

        $tipoPrenotazione = 'App\\Models\\Prenotazione';
        $adesso = now();

        DB::table('prenotazioni')
            ->join('accounts', 'accounts.id', '=', 'prenotazioni.account_id')
            ->join('soci', function ($join) {
                $join->on('soci.id', '=', 'accounts.socio_id')
                    ->on('soci.associazione_id', '=', 'prenotazioni.associazione_id');
            })
            ->leftJoin('eventi', 'eventi.id', '=', 'prenotazioni.evento_id')
            ->where('prenotazioni.importo_totale', '>', 0)
            ->select('prenotazioni.*', 'soci.id as socio_id', 'soci.sede_id as socio_sede_id', 'eventi.titolo as evento_titolo', 'eventi.data_evento as evento_data')
            ->orderBy('prenotazioni.id')
            ->chunk(500, function ($prenotazioni) use ($tipoPrenotazione, $adesso): void {
                $righe = [];
                foreach ($prenotazioni as $p) {
                    $titolo = $p->evento_titolo !== null
                        ? '«'.$p->evento_titolo.'» del '.date('d/m/Y', strtotime((string) $p->evento_data))
                        : 'evento';
                    $base = [
                        'associazione_id' => $p->associazione_id,
                        'socio_id' => $p->socio_id,
                        'sede_id' => $p->socio_sede_id,
                        'metodo' => null,
                        'origine_type' => $tipoPrenotazione,
                        'origine_id' => $p->id,
                        'progressivo' => 1,
                        'storno_di_id' => null,
                        'registrato_da' => null,
                        'created_at' => $adesso,
                        'updated_at' => $adesso,
                    ];
                    if (in_array($p->stato, ['in_attesa_pagamento', 'confermata'], true)) {
                        $righe[] = array_merge($base, [
                            'id' => (string) Str::uuid(),
                            'tipo' => 'addebito',
                            'importo' => $p->importo_totale,
                            'data' => substr((string) ($p->created_at ?? $adesso), 0, 10),
                            'descrizione' => mb_substr("Evento {$titolo} (prenotazione {$p->codice}, {$p->posti} ".((int) $p->posti === 1 ? 'posto' : 'posti').')', 0, 255),
                        ]);
                    }
                    if ($p->pagata_at !== null) {
                        $righe[] = array_merge($base, [
                            'id' => (string) Str::uuid(),
                            'tipo' => 'pagamento',
                            'importo' => -1 * (float) $p->importo_totale,
                            'data' => substr((string) $p->pagata_at, 0, 10),
                            'descrizione' => mb_substr("Pagamento prenotazione {$p->codice} (evento {$titolo})", 0, 255),
                            'metodo' => $p->gateway,
                        ]);
                    }
                }
                if ($righe !== []) {
                    DB::table('estratto_conto_righe')->insertOrIgnore($righe);
                }
            });
    }

    public function down(): void
    {
        DB::table('estratto_conto_righe')->where('origine_type', 'App\\Models\\Prenotazione')->delete();

        Schema::table('ricevute', function (Blueprint $table) {
            $table->dropForeign(['prenotazione_id']);
            $table->dropUnique(['prenotazione_id']);
            $table->dropColumn('prenotazione_id');
        });
    }
};
