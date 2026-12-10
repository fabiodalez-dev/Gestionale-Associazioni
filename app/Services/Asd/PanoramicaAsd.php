<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\Quota;
use App\Models\Socio;
use Closure;
use Illuminate\Support\Collection;

/**
 * Riquadri della dashboard per la modalità ASD/SSD (issue #83): certificati
 * medici (fase 1), lezioni di oggi e carnet in esaurimento (fase 6).
 *
 * Solo in vista tenant con la modalità attiva; ogni riquadro solo per chi
 * ha il permesso del modulo (null altrimenti). Le query passano dai global
 * scope del tenant e del perimetro di sede.
 */
class PanoramicaAsd
{
    /** Certificati da sistemare mostrati nel riquadro. */
    public const RIGHE_CERTIFICATI = 5;

    /** Carnet in esaurimento mostrati nel riquadro. */
    public const RIGHE_CARNET = 8;

    /** Un carnet che scade entro questi giorni è in esaurimento. */
    public const GIORNI_SCADENZA_CARNET = 14;

    public function __construct(private readonly CertificatiMedici $certificati) {}

    /**
     * @param  Closure(string): bool  $puo  permesso dell'utente corrente
     * @return array{certificati: array{conteggi: array<string, int>, da_sistemare: Collection<int, CertificatoSocio>}|null, lezioni: Collection<int, array{evento: Evento, iscritti: int, presenti: int}>|null, carnet: Collection<int, Carnet>|null}|null
     */
    public function calcola(Closure $puo): ?array
    {
        $tenantId = Socio::currentAssociazioneId();
        $associazione = $tenantId !== null ? Associazione::query()->find($tenantId) : null;
        if ($associazione === null || ! $associazione->asd()->attiva) {
            return null;
        }

        $vediCorsi = $puo('corsi.view');

        return [
            'certificati' => $puo('soci.view') && $puo('documenti.view') ? $this->certificati($associazione) : null,
            'lezioni' => $vediCorsi ? $this->lezioniDiOggi() : null,
            'carnet' => $vediCorsi ? $this->carnetInEsaurimento($associazione->asd()->carnet_soglia_avviso) : null,
        ];
    }

    /**
     * Incassato dell'anno diviso per categoria di quota (associativa, corsi,
     * carnet, centri estivi), solo le categorie con incassi. Null con la
     * modalità spenta o in vista globale.
     *
     * @return array<string, float>|null
     */
    public function incassatoPerCategoria(int $anno): ?array
    {
        $tenantId = Socio::currentAssociazioneId();
        $associazione = $tenantId !== null ? Associazione::query()->find($tenantId) : null;
        if ($associazione === null || ! $associazione->asd()->attiva) {
            return null;
        }

        $totali = Quota::query()
            ->whereNotNull('data_pagamento')
            ->where('anno', $anno)
            ->selectRaw('categoria, sum(importo) as totale')
            ->groupBy('categoria')
            ->pluck('totale', 'categoria');

        $perCategoria = [];
        foreach (array_keys(Quota::CATEGORIE) as $categoria) {
            if (isset($totali[$categoria])) {
                $perCategoria[$categoria] = (float) $totali[$categoria];
            }
        }

        return $perCategoria;
    }

    /**
     * Certificati dei soci attivi per stato e i primi da sistemare
     * (scaduti, poi in scadenza, per data).
     *
     * @return array{conteggi: array<string, int>, da_sistemare: Collection<int, CertificatoSocio>}
     */
    private function certificati(Associazione $associazione): array
    {
        $elenco = $this->certificati->elenco($associazione->asd());
        $daSistemare = $elenco
            ->filter(fn (CertificatoSocio $riga) => in_array($riga->stato, [CertificatiMedici::STATO_SCADUTO, CertificatiMedici::STATO_IN_SCADENZA], true))
            ->sortBy(fn (CertificatoSocio $riga) => $riga->documento?->data_scadenza?->toDateString() ?? '')
            ->take(self::RIGHE_CERTIFICATI)
            ->values();

        return [
            'conteggi' => $this->certificati->conteggi($elenco),
            'da_sistemare' => $daSistemare,
        ];
    }

    /**
     * Lezioni dei corsi in calendario oggi, in ordine di orario, con gli
     * iscritti attivi al corso e i presenti già registrati (check-in).
     *
     * @return Collection<int, array{evento: Evento, iscritti: int, presenti: int}>
     */
    private function lezioniDiOggi(): Collection
    {
        $lezioni = Evento::query()
            ->with('corso:id,nome')
            ->whereNotNull('corso_id')
            ->whereDate('data_evento', today()->toDateString())
            ->orderBy('data_evento')
            ->get();

        if ($lezioni->isEmpty()) {
            return collect();
        }

        $iscritti = IscrizioneCorso::query()
            ->whereIn('corso_id', $lezioni->pluck('corso_id')->unique())
            ->where('stato', IscrizioneCorso::STATO_ATTIVA)
            ->selectRaw('corso_id, count(*) as numero')
            ->groupBy('corso_id')
            ->pluck('numero', 'corso_id');

        $presenti = EventoPartecipante::query()
            ->whereIn('evento_id', $lezioni->pluck('id'))
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->selectRaw('evento_id, count(*) as numero')
            ->groupBy('evento_id')
            ->pluck('numero', 'evento_id');

        return $lezioni->map(fn (Evento $lezione) => [
            'evento' => $lezione,
            'iscritti' => (int) ($iscritti[$lezione->corso_id] ?? 0),
            'presenti' => (int) ($presenti[$lezione->id] ?? 0),
        ])->values();
    }

    /**
     * Carnet utilizzabili con pochi ingressi residui (al massimo la soglia)
     * o che scadono entro GIORNI_SCADENZA_CARNET giorni; prima i più vicini
     * a finire.
     *
     * @return Collection<int, Carnet>
     */
    private function carnetInEsaurimento(int $soglia): Collection
    {
        $limiteScadenza = today()->addDays(self::GIORNI_SCADENZA_CARNET)->toDateString();

        return Carnet::query()
            ->utilizzabili()
            ->with('socio:id,nome,cognome')
            ->where(fn ($q) => $q->where('ingressi_residui', '<=', $soglia)
                ->orWhere(fn ($q) => $q->whereNotNull('data_scadenza')->whereDate('data_scadenza', '<=', $limiteScadenza)))
            ->orderBy('ingressi_residui')
            ->orderByRaw('data_scadenza is null')
            ->orderBy('data_scadenza')
            ->limit(self::RIGHE_CARNET)
            ->get();
    }
}
