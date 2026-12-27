<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\EventiVita\PresenzeSociService;
use App\Settings\AsdSettings;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Riquadri della dashboard per la modalità ASD/SSD (issue #83): certificati
 * medici (fase 1), lezioni di oggi e carnet in esaurimento (fase 6, soglie
 * in AsdSettings).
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

    /** Lezioni di oggi mostrate nel riquadro; le altre nel conteggio, con il link al calendario. */
    public const RIGHE_LEZIONI = 8;

    /**
     * Fuso delle date degli eventi: data_evento è l'ora locale salvata
     * senza conversione, mentre l'applicazione gira in UTC.
     */
    public const FUSO_EVENTI = 'Europe/Rome';

    public function __construct(private readonly CertificatiMedici $certificati) {}

    /**
     * @param  Closure(string): bool  $puo  permesso dell'utente corrente
     * @return array{certificati: array{conteggi: array<string, int>, da_sistemare: Collection<int, CertificatoSocio>}|null, lezioni: array{elenco: Collection<int, array{evento: Evento, istruttori: list<string>, iscritti: int, presenti: int}>, altre: int, mese: string}|null, carnet: array{elenco: Collection<int, Carnet>, soglia: int, giorni_scadenza: int}|null}|null
     */
    public function calcola(Closure $puo): ?array
    {
        $tenantId = Socio::currentAssociazioneId();
        $associazione = $tenantId !== null ? Associazione::query()->find($tenantId) : null;
        if ($associazione === null || $associazione->corsi() === null) {
            return null;
        }

        $vediCorsi = $puo('corsi.view');

        return [
            'certificati' => $associazione->asd()->attiva && $puo('soci.view') && $puo('documenti.view') ? $this->certificati($associazione) : null,
            'lezioni' => $vediCorsi ? $this->lezioniDiOggi() : null,
            'carnet' => $vediCorsi ? $this->carnetInEsaurimento($associazione->asd()) : null,
        ];
    }

    /**
     * Incassato dell'anno diviso per categoria di quota (associativa, corsi,
     * carnet, centri estivi), solo le categorie con incassi. Null con la
     * corsi spenti o in vista globale.
     *
     * @return array<string, float>|null
     */
    public function incassatoPerCategoria(int $anno): ?array
    {
        $tenantId = Socio::currentAssociazioneId();
        $associazione = $tenantId !== null ? Associazione::query()->find($tenantId) : null;
        if ($associazione === null || $associazione->corsi() === null) {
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
     * (scaduti, poi in scadenza, per data): query aggregate, senza caricare
     * tutti i soci e i certificati a ogni apertura della dashboard.
     *
     * @return array{conteggi: array<string, int>, da_sistemare: Collection<int, CertificatoSocio>}
     */
    private function certificati(Associazione $associazione): array
    {
        $asd = $associazione->asd();

        return [
            'conteggi' => $this->certificati->conteggiAggregati($asd),
            'da_sistemare' => $this->certificati->daSistemare($asd, self::RIGHE_CERTIFICATI),
        ];
    }

    /**
     * Lezioni dei corsi in calendario oggi (giorno di Roma), in ordine di
     * orario, con chi le tiene, gli iscritti attivi al corso e i presenti già registrati
     * (check-in). Fuori le lezioni archiviate, quelle annullate (eliminate,
     * anche con l'annullo della serie) e quelle di corsi eliminati o
     * archiviati. Al massimo RIGHE_LEZIONI righe: le altre si contano.
     *
     * @return array{elenco: Collection<int, array{evento: Evento, istruttori: list<string>, iscritti: int, presenti: int}>, altre: int, mese: string}
     */
    private function lezioniDiOggi(): array
    {
        $oggi = now(self::FUSO_EVENTI);
        $giorno = $oggi->toDateString();

        $query = Evento::query()->nonAnnullati()
            ->whereNotNull('corso_id')
            ->whereHas('corso', fn (Builder $q) => $q->where('stato', '!=', Corso::STATO_ARCHIVIATO))
            ->where('stato_pubblicazione', '!=', Evento::STATO_ARCHIVIATO)
            ->whereBetween('data_evento', [$giorno.' 00:00:00', $giorno.' 23:59:59']);

        $lezioni = (clone $query)
            ->with(['corso:id,nome', 'corso.assegnazioniIstruttori.istruttore:id,nome,cognome', 'istruttore:id,nome,cognome'])
            ->orderBy('data_evento')
            ->orderBy('titolo')
            ->limit(self::RIGHE_LEZIONI)
            ->get();

        $totale = $lezioni->count() < self::RIGHE_LEZIONI ? $lezioni->count() : $query->count();
        $vuoto = ['elenco' => collect(), 'altre' => 0, 'mese' => $oggi->format('Y-m')];

        if ($lezioni->isEmpty()) {
            return $vuoto;
        }

        $iscritti = IscrizioneCorso::query()
            ->whereIn('corso_id', $lezioni->pluck('corso_id')->unique())
            ->where('stato', IscrizioneCorso::STATO_ATTIVA)
            ->selectRaw('corso_id, count(*) as numero')
            ->groupBy('corso_id')
            ->pluck('numero', 'corso_id');

        // Stesso conteggio del kiosk: anche i posti entrati con le
        // prenotazioni, se la lezione è aperta alle prenotazioni
        $presenze = app(PresenzeSociService::class);

        return [
            'elenco' => $lezioni->map(fn (Evento $lezione) => [
                'evento' => $lezione,
                'istruttori' => self::istruttoriDi($lezione),
                'iscritti' => (int) ($iscritti[$lezione->corso_id] ?? 0),
                'presenti' => $presenze->presenzeRegistrate($lezione),
            ])->values(),
            'altre' => max(0, $totale - self::RIGHE_LEZIONI),
        ] + $vuoto;
    }

    /**
     * Chi tiene la lezione: l'istruttore indicato, altrimenti tutti quelli
     * assegnati al corso. Se quello indicato è stato eliminato l'elenco è
     * vuoto: gli altri del corso non lo sostituiscono.
     *
     * @return list<string>
     */
    private static function istruttoriDi(Evento $lezione): array
    {
        $istruttori = $lezione->istruttore_id !== null
            ? collect([$lezione->istruttore])
            : $lezione->corso?->assegnazioniIstruttori->map(fn (CorsoIstruttore $a): ?Istruttore => $a->istruttore) ?? collect();

        return $istruttori->filter()->map(fn (Istruttore $i): string => $i->nome_completo)->sort()->values()->all();
    }

    /**
     * Carnet utilizzabili con pochi ingressi residui (al massimo
     * carnet_soglia_avviso) o che scadono entro carnet_giorni_scadenza
     * giorni (0 = la scadenza non conta); prima i più vicini a finire.
     *
     * Chi ha già rinnovato non compare: resta fuori il carnet di un socio
     * che ha un altro carnet utilizzabile, valido per lo stesso corso (o
     * per tutti) e a sua volta non in esaurimento.
     *
     * @return array{elenco: Collection<int, Carnet>, soglia: int, giorni_scadenza: int}
     */
    private function carnetInEsaurimento(AsdSettings $impostazioni): array
    {
        $soglia = $impostazioni->carnet_soglia_avviso;
        $giorni = $impostazioni->carnet_giorni_scadenza;
        $oggi = now(self::FUSO_EVENTI)->toDateString();
        $limiteScadenza = now(self::FUSO_EVENTI)->addDays($giorni)->toDateString();

        $elenco = Carnet::query()
            ->utilizzabili()
            ->with('socio:id,nome,cognome')
            ->where(function (Builder $q) use ($soglia, $giorni, $limiteScadenza): void {
                $q->where('carnet.ingressi_residui', '<=', $soglia);
                if ($giorni > 0) {
                    $q->orWhere(fn (Builder $w) => $w->whereNotNull('carnet.data_scadenza')
                        ->whereDate('carnet.data_scadenza', '<=', $limiteScadenza));
                }
            })
            ->whereNotExists(function (QueryBuilder $rinnovo) use ($soglia, $giorni, $oggi, $limiteScadenza): void {
                $rinnovo->selectRaw('1')
                    ->from('carnet as rinnovo')
                    ->whereColumn('rinnovo.socio_id', 'carnet.socio_id')
                    ->whereColumn('rinnovo.id', '!=', 'carnet.id')
                    ->where('rinnovo.stato', Carnet::STATO_ATTIVO)
                    ->where('rinnovo.ingressi_residui', '>', $soglia)
                    ->where(fn (QueryBuilder $c) => $c->whereNull('rinnovo.corso_id')
                        ->orWhereColumn('rinnovo.corso_id', 'carnet.corso_id'))
                    // Il rinnovo conta se non scade a sua volta nella finestra
                    ->where(fn (QueryBuilder $c) => $c->whereNull('rinnovo.data_scadenza')
                        ->orWhereDate('rinnovo.data_scadenza', $giorni > 0 ? '>' : '>=', $giorni > 0 ? $limiteScadenza : $oggi));
            })
            ->orderBy('carnet.ingressi_residui')
            ->orderByRaw('carnet.data_scadenza is null')
            ->orderBy('carnet.data_scadenza')
            ->limit(self::RIGHE_CARNET)
            ->get();

        return ['elenco' => $elenco, 'soglia' => $soglia, 'giorni_scadenza' => $giorni];
    }
}
