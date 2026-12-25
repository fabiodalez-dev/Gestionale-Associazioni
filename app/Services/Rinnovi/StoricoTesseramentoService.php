<?php

namespace App\Services\Rinnovi;

use App\Models\EventoPartecipante;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Storico tesseramento del socio (f.6 del piano Vita sociale): timeline
 * per anno con tessere, quote/pagamenti e presenze agli eventi
 * (partecipazioni confermate, cioè con check-in).
 */
class StoricoTesseramentoService
{
    /**
     * Timeline per anno (decrescente). Le chiavi 'tessere' e 'quote'
     * contengono le Collection di Tessera/Quota dell'anno. Senza $conQuote
     * (chi guarda non ha quote.view) non compaiono né le quote né gli anni
     * che hanno solo quelle.
     *
     * @return Collection<int, array{
     *     anno: int,
     *     tessere: Collection<int|string, mixed>,
     *     quote: Collection<int|string, mixed>,
     *     presenze: int
     * }>
     */
    public function timeline(Socio $socio, bool $conQuote = true): Collection
    {
        $tessere = Tessera::allTenants()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->orderByDesc('data_emissione')
            ->get()
            ->groupBy(fn (Tessera $t) => (int) $t->anno_validita);

        // Storico del tesseramento: solo le quote sociali (non corsi e carnet)
        $quote = ($conQuote ? Quota::allTenants()
            ->associative()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->orderByDesc('data_scadenza')
            ->get() : collect())
            ->groupBy(fn (Quota $q) => (int) $q->anno);

        // Estrazione anno e mese portabile: strftime su SQLite (test),
        // YEAR()/MONTH() su MySQL
        $connection = DB::connection()->getDriverName();
        $annoExpr = $connection === 'sqlite'
            ? "CAST(strftime('%Y', eventi.data_evento) AS INTEGER)"
            : 'YEAR(eventi.data_evento)';
        $meseExpr = $connection === 'sqlite'
            ? "CAST(strftime('%m', eventi.data_evento) AS INTEGER)"
            : 'MONTH(eventi.data_evento)';
        // Le presenze vanno nell'anno sociale come tessere e quote: con la
        // stagione sportiva marzo 2027 è della stagione 2026/27 (issue #83)
        $annoSociale = AnnoSociale::delSocio($socio);

        $presenze = EventoPartecipante::allTenants()
            ->join('eventi', 'eventi.id', '=', 'eventi_partecipanti.evento_id')
            ->where('eventi_partecipanti.associazione_id', $socio->associazione_id)
            ->where('eventi_partecipanti.socio_id', $socio->id)
            ->where('eventi_partecipanti.stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->whereNull('eventi.annullato_at')
            ->selectRaw("{$annoExpr} as anno_evento, {$meseExpr} as mese_evento, COUNT(*) as cnt")
            ->groupBy('anno_evento', 'mese_evento')
            ->toBase()
            ->get()
            ->groupBy(fn ($riga) => $annoSociale->corrente(Carbon::create((int) $riga->anno_evento, (int) $riga->mese_evento, 1)))
            ->map(fn ($righe) => (int) $righe->sum('cnt'));

        $anni = $tessere->keys()
            ->merge($quote->keys())
            ->merge($presenze->keys())
            ->unique()
            ->sortDesc()
            ->values();

        return $anni->map(fn (int $anno) => [
            'anno' => $anno,
            'tessere' => $tessere->get($anno, collect()),
            'quote' => $quote->get($anno, collect()),
            'presenze' => (int) $presenze->get($anno, 0),
        ]);
    }
}
