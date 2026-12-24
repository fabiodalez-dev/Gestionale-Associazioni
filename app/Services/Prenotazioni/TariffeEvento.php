<?php

namespace App\Services\Prenotazioni;

use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\PrenotazioneRiga;
use App\Models\TariffaEvento;

/** Calcola posti e righe di una prenotazione dalle tariffe scelte. */
class TariffeEvento
{
    /**
     * Da chiamare dentro il mutex dell'evento: conta le quantità già
     * prenotate. Senza tariffe né extra restituisce nessuna riga e vale il
     * prezzo dell'evento.
     *
     * @param  array<string, int>  $scelte  tariffa_id => quantità
     * @return array{posti: int, righe: list<array{tariffa_id: string|null, nome: string, prezzo: float, quantita: int, extra: bool}>}
     */
    public function componi(Evento $evento, int $posti, array $scelte, bool $socio): array
    {
        $scelte = array_filter($scelte, fn (int $quantita) => $quantita > 0);
        $tariffe = TariffaEvento::query()->withoutGlobalScopes()->where('evento_id', $evento->id)->attive()
            ->orderBy('extra')->orderByDesc('prezzo')->orderBy('id')->get();
        if (array_diff(array_keys($scelte), $tariffe->modelKeys()) !== []) {
            throw PrenotazioneException::tariffaNonValida();
        }
        $aTariffa = $tariffe->contains('extra', false);
        if ($aTariffa) {
            $posti = (int) $tariffe->where('extra', false)->sum(fn (TariffaEvento $t) => $scelte[$t->id] ?? 0);
            if ($posti === 0) {
                throw PrenotazioneException::tariffaMancante();
            }
        }

        $righe = [];
        foreach ($tariffe as $tariffa) {
            $quantita = $scelte[$tariffa->id] ?? 0;
            if ($quantita === 0) {
                continue;
            }
            if ($tariffa->riservata_soci && ! $socio) {
                throw PrenotazioneException::tariffaPerSoci($tariffa->nome);
            }
            if ($tariffa->extra && $quantita > $posti) {
                throw PrenotazioneException::troppiExtra($tariffa->nome);
            }
            if ($tariffa->quantita_massima !== null && $this->prenotate($tariffa) + $quantita > $tariffa->quantita_massima) {
                throw PrenotazioneException::tariffaEsaurita($tariffa->nome);
            }
            $righe[] = ['tariffa_id' => $tariffa->id, 'nome' => $tariffa->nome, 'prezzo' => (float) $tariffa->prezzo, 'quantita' => $quantita, 'extra' => $tariffa->extra];
        }
        if ($righe !== [] && ! $aTariffa) {
            // Solo extra: il posto resta al prezzo dell'evento
            array_unshift($righe, ['tariffa_id' => null, 'nome' => __('Posto'), 'prezzo' => (float) $evento->prezzo, 'quantita' => $posti, 'extra' => false]);
        }

        return ['posti' => $posti, 'righe' => $righe];
    }

    /** Conta anche la lista d'attesa: così una promozione non supera mai il massimo. */
    private function prenotate(TariffaEvento $tariffa): int
    {
        return (int) PrenotazioneRiga::query()->withoutGlobalScopes()->where('tariffa_id', $tariffa->id)
            ->whereIn('prenotazione_id', Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $tariffa->evento_id)
                ->whereIn('stato', [...Prenotazione::STATI_ATTIVI, Prenotazione::STATO_LISTA_ATTESA])->select('id'))
            ->sum('quantita');
    }
}
