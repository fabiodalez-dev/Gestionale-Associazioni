<?php

namespace App\Services\Dashboard;

use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Istruttore;
use App\Models\OreIstruttore;
use App\Models\Utente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Riquadro della bacheca con le lezioni di oggi (#115, parte della #83).
 *
 * Lezione: evento di una serie ricorrente oppure che richiede un carnet
 * (corsi e palestre), con la data di inizio nella giornata di oggi a Roma
 * (le date degli eventi sono ore locali salvate senza conversione). Gli eventi annullati (eliminati, anche con
 * l'annullo della serie) e quelli archiviati restano fuori; le bozze
 * restano dentro, perché lo stato di pubblicazione riguarda solo il
 * frontend pubblico.
 *
 * Solo in vista tenant e per chi vede gli eventi (EventoPolicy::viewAny),
 * nel perimetro di sede dell'utente (global scope dell'Evento). Gli
 * istruttori (dal registro delle ore collegato all'evento, #103) solo a chi
 * vede gli istruttori. Query fisse: eventi con i conteggi, totale, ore.
 */
class LezioniOggiDashboard
{
    /** Righe mostrate nel riquadro; il resto è nel conteggio. */
    private const RIGHE = 8;

    /**
     * Dati del riquadro, null se non va mostrato.
     *
     * @return array{elenco: Collection<int, array{evento: Evento, iscritti: int, prenotati: int, istruttori: list<string>}>, altri: int}|null
     */
    public function calcola(Utente $utente): ?array
    {
        if (Evento::currentAssociazioneId() === null || ! $utente->can('viewAny', Evento::class)) {
            return null;
        }

        $oggi = now('Europe/Rome')->toDateString();
        $query = Evento::query()
            // data_evento è l'ora locale salvata così com'è (nessuna conversione dal fuso):
            // "oggi" è il giorno di Roma, come nell'intestazione della bacheca, anche
            // tra mezzanotte e l'una o le due quando il giorno UTC è ancora quello prima
            ->whereBetween('data_evento', [$oggi.' 00:00:00', $oggi.' 23:59:59'])
            ->where(fn (Builder $q) => $q->whereNotNull('serie_id')->orWhere('richiede_carnet', true))
            ->where('stato_pubblicazione', '!=', Evento::STATO_ARCHIVIATO);

        $eventi = (clone $query)
            ->with('spazio:id,nome')
            ->withCount(['partecipanti as iscritti' => fn (Builder $q) => $q
                ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)])
            ->conPostiOccupati()
            ->orderBy('data_evento')
            ->orderBy('titolo')
            ->limit(self::RIGHE)
            ->get();

        if ($eventi->isEmpty()) {
            return null;
        }

        $totale = $eventi->count() < self::RIGHE ? $eventi->count() : $query->count();

        // Istruttori per evento, dal registro delle ore: una sola query
        /** @var array<string, list<string>> $istruttori */
        $istruttori = [];
        if ($utente->can('viewAny', Istruttore::class)) {
            $ore = OreIstruttore::query()
                ->whereIn('evento_id', $eventi->modelKeys())
                ->with('istruttore:id,associazione_id,nome,cognome')
                ->get(['id', 'associazione_id', 'evento_id', 'istruttore_id']);
            foreach ($ore as $riga) {
                $nome = $riga->istruttore->nome_completo;
                if ($riga->evento_id !== null && ! in_array($nome, $istruttori[$riga->evento_id] ?? [], true)) {
                    $istruttori[$riga->evento_id][] = $nome;
                }
            }
        }

        return [
            'elenco' => $eventi->map(fn (Evento $evento) => [
                'evento' => $evento,
                'iscritti' => (int) $evento->getAttribute('iscritti'),
                'prenotati' => (int) $evento->getAttribute('posti_occupati'),
                'istruttori' => $istruttori[$evento->id] ?? [],
            ])->values(),
            'altri' => max(0, $totale - self::RIGHE),
        ];
    }
}
