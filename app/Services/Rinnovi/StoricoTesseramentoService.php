<?php

namespace App\Services\Rinnovi;

use App\Models\EventoPartecipante;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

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

        // Le presenze vanno nell'anno sociale come tessere e quote: con la
        // stagione sportiva marzo 2027 è della stagione 2026/27 (issue #83).
        // Per giorno: l'anno sociale può cominciare a metà mese (issue #220)
        $annoSociale = AnnoSociale::delSocio($socio);

        $presenze = EventoPartecipante::allTenants()
            ->join('eventi', 'eventi.id', '=', 'eventi_partecipanti.evento_id')
            ->where('eventi_partecipanti.associazione_id', $socio->associazione_id)
            ->where('eventi_partecipanti.socio_id', $socio->id)
            ->where('eventi_partecipanti.stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->whereNull('eventi.annullato_at')
            ->selectRaw('DATE(eventi.data_evento) as giorno, COUNT(*) as cnt')
            ->groupBy('giorno')
            ->toBase()
            ->get()
            ->groupBy(fn ($riga) => $annoSociale->corrente(Carbon::parse($riga->giorno)))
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
