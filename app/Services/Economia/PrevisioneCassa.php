<?php

namespace App\Services\Economia;

use App\Models\Bando;
use App\Models\CategoriaMovimento;
use App\Models\CompensoIstruttore;
use App\Models\Conto;
use App\Models\DonazioneRicorrente;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\PropostaMovimento;
use App\Models\Quota;
use App\Models\RimborsoPrenotazione;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Support\OraItaliana;
use App\Support\ScorporoIva;
use App\Support\VociRendiconto;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Quanto denaro ci sarà nei prossimi mesi: saldo di oggi dei conti, più ciò
 * che si aspetta e meno ciò che è da pagare. Sola lettura. Ogni euro arriva da
 * una fonte sola: chi è già pagato sta nel saldo e non fra le attese. Somme in
 * centesimi interi.
 *
 * @phpstan-type Voce array{fonte: string, descrizione: string, data: Carbon|null, centesimi: int, pieno: int, numero: int}
 * @phpstan-type Mese array{inizio: Carbon, entrate: int, uscite: int, saldo: int, minimo: int, voci: list<Voce>}
 */
class PrevisioneCassa
{
    public const PERIODI = [3, 6, 12];

    public const FONTI = [
        'quote' => 'Quote e rate dei corsi',
        'eventi' => 'Saldi degli eventi',
        'fatture_emesse' => 'Fatture emesse',
        'bandi' => 'Contributi dei bandi',
        'donazioni' => 'Donazioni ricorrenti',
        'ricorrenti' => 'Movimenti ricorrenti',
        'registrati' => 'Già in prima nota con data futura',
        'fatture_ricevute' => 'Fatture dei fornitori',
        'rimborsi' => 'Rimborsi approvati',
        'rimborsi_eventi' => 'Rimborsi degli eventi',
        'compensi' => 'Compensi liquidati',
    ];

    /** Fonti le cui righe dicono il nome di una persona. */
    public const CON_NOMI = ['quote', 'eventi', 'fatture_emesse', 'donazioni', 'rimborsi', 'rimborsi_eventi', 'compensi'];

    private Carbon $oggi;

    private Carbon $fine;

    public function __construct(private readonly SaldiConti $saldi) {}

    /**
     * Dal giorno di oggi alla fine del mese che viene dopo il numero di mesi scelto.
     *
     * @param  list<string>  $riservate  fonti di cui mostrare solo il totale, senza righe né nomi
     * @return array{conti: list<array{nome: string, saldo: float}>, saldo: int, senza_conto: int, percentuali: array{associative: int|null, altre: int|null}, mesi: list<Mese>, scadute: list<Voce>, senza_data: list<Voce>}
     */
    public function calcola(int $mesi, array $riservate = []): array
    {
        $this->oggi = Carbon::parse(now('Europe/Rome')->toDateString());
        $this->fine = $this->oggi->copy()->startOfMonth()->addMonths($mesi)->endOfMonth();

        $conti = [];
        $contiId = [];
        $saldo = 0;
        foreach (Conto::query()->where('attivo', true)->orderBy('nome')->get() as $conto) {
            $al = $this->saldi->al($conto, $this->oggi);
            if ($al !== null) {
                $conti[] = ['nome' => $conto->nome, 'saldo' => $al];
                $contiId[] = $conto->id;
                $saldo += ScorporoIva::inCentesimi($al);
            }
        }
        $percentuali = $this->percentuali();
        /** @var list<string> $giroconti */
        $giroconti = CategoriaMovimento::query()->where('voce_rendiconto', VociRendiconto::ESCLUSA)->pluck('id')->all();

        $voci = [
            ...$this->quote($percentuali),
            ...$this->eventi(),
            ...$this->fatture(),
            ...$this->ricorrenti($giroconti),
            ...$this->bandi($giroconti),
            ...$this->donazioni(),
            ...$this->registrati($contiId, $giroconti),
            ...$this->daPagare(),
        ];

        $gruppi = ['scadute' => [], 'senza_data' => []];
        $perMese = [];
        foreach ($voci as $voce) {
            if ($voce['data'] === null) {
                $gruppi['senza_data'][] = $voce;
            } elseif ($voce['data']->lt($this->oggi)) {
                $gruppi['scadute'][] = $voce;
            } elseif ($voce['data']->lte($this->fine)) {
                $perMese[$voce['data']->format('Y-m')][] = $voce;
            }
        }

        $tabella = [];
        $corrente = $saldo;
        for ($inizio = $this->oggi->copy()->startOfMonth(); $inizio->lte($this->fine); $inizio = $inizio->copy()->addMonth()) {
            // Nello stesso giorno prima le uscite: il saldo più basso è quello prudente
            $delMese = collect($perMese[$inizio->format('Y-m')] ?? [])->sortBy([['data', 'asc'], ['centesimi', 'asc']])->values()->all();
            $minimo = $corrente;
            $entrate = $uscite = 0;
            foreach ($delMese as $voce) {
                $corrente += $voce['centesimi'];
                $minimo = min($minimo, $corrente);
                $voce['centesimi'] > 0 ? $entrate += $voce['centesimi'] : $uscite -= $voce['centesimi'];
            }
            $tabella[] = ['inizio' => $inizio, 'entrate' => $entrate, 'uscite' => $uscite, 'saldo' => $corrente, 'minimo' => $minimo, 'voci' => $this->riserva($delMese, $riservate)];
        }

        return [
            'conti' => $conti,
            'saldo' => $saldo,
            'senza_conto' => $conti === [] ? 0 : Movimento::query()->whereNull('conto_id')->whereDate('data', '>=', (string) Conto::query()->where('attivo', true)->min('saldo_dal'))->count(),
            'percentuali' => $percentuali,
            'mesi' => $tabella,
            'scadute' => $this->riserva($gruppi['scadute'], $riservate),
            'senza_data' => $this->riserva($gruppi['senza_data'], $riservate),
        ];
    }

    /**
     * Parte delle quote dell'esercizio prima che è stata pagata, in
     * percentuale. Null se non ce n'erano.
     *
     * @return array{associative: int|null, altre: int|null}
     */
    private function percentuali(): array
    {
        $calendario = CalendarioEsercizi::delTenant();
        [$dal, $al] = $calendario->giorni($calendario->corrente() - 1);
        $calcola = function (string $confronto) use ($dal, $al): ?int {
            $totali = Quota::query()->senzaCestinati()->where('categoria', $confronto, Quota::CATEGORIA_ASSOCIATIVA)
                ->whereDate('data_scadenza', '>=', $dal)->whereDate('data_scadenza', '<=', $al)
                ->selectRaw('SUM(importo) as attese, SUM(CASE WHEN data_pagamento IS NULL THEN 0 ELSE importo END) as pagate')->toBase()->first();
            $attese = ScorporoIva::inCentesimi($totali->attese ?? 0);

            return $attese <= 0 ? null : (int) round(ScorporoIva::inCentesimi($totali->pagate ?? 0) * 100 / $attese);
        };

        return ['associative' => $calcola('='), 'altre' => $calcola('!=')];
    }

    /**
     * Ogni rata di un corso è già una quota a sé, e anche gli addebiti SEPA in
     * attesa sono quote: qui passano una volta sola.
     *
     * @param  array{associative: int|null, altre: int|null}  $percentuali
     * @return list<Voce>
     */
    private function quote(array $percentuali): array
    {
        $aperte = Quota::query()->with('socio')->whereNull('data_pagamento')->where('importo', '>', 0)
            ->whereDate('data_scadenza', '<=', $this->fine)
            ->whereHas('socio', fn ($q) => $q->whereNotIn('stato', Socio::STATI_FUORI))->get();
        $chiave = fn (Quota $q): string => ($q->isAssociativa() ? 'associative' : 'altre').$q->data_scadenza->format('Y-m');
        // Chi ha pagato prima della scadenza è già nel saldo: la percentuale vale
        // sul totale del mese, e dalle altre ci si aspetta solo ciò che manca
        $pagate = Quota::query()->whereNotNull('data_pagamento')->where('importo', '>', 0)
            ->whereDate('data_scadenza', '>=', $this->oggi->copy()->startOfMonth())->whereDate('data_scadenza', '<=', $this->fine)
            ->get(['id', 'categoria', 'data_scadenza', 'importo'])->groupBy($chiave)
            ->map(fn ($gruppo): int => $gruppo->sum(fn (Quota $q): int => ScorporoIva::inCentesimi($q->importo)));
        $pesi = $aperte->groupBy($chiave)->map(function ($gruppo, string $nome) use ($pagate, $percentuali): float {
            $attese = $gruppo->sum(fn (Quota $q): int => ScorporoIva::inCentesimi($q->importo));
            $arrivate = $pagate[$nome] ?? 0;
            $parte = ($percentuali[str_starts_with($nome, 'associative') ? 'associative' : 'altre'] ?? 100) / 100;

            return max(0, $parte * ($attese + $arrivate) - $arrivate) / $attese;
        });

        return array_values($aperte->map(function (Quota $q) use ($chiave, $pesi): array {
            $pieno = ScorporoIva::inCentesimi($q->importo);

            return $this->voce('quote', ($q->isAssociativa() ? 'Quota '.$q->annoScritto() : $q->tipo).' di '.$q->socio?->nome_completo, $q->data_scadenza, (int) round($pieno * $pesi[$chiave($q)]), $pieno);
        })->all());
    }

    /** @return list<Voce> */
    private function eventi(): array
    {
        return array_values(PagamentoPrenotazione::query()->with(['prenotazione.evento', 'prenotazione.account', 'prenotazione.socioTutelato'])
            ->where('tipo', PagamentoPrenotazione::SALDO)->whereNull('pagato_at')
            ->whereHas('prenotazione', fn ($q) => $q->where('stato', Prenotazione::STATO_ACCONTO_PAGATO))
            ->get()->map(fn (PagamentoPrenotazione $p) => $this->voce('eventi',
                ($p->prenotazione->evento->titolo ?? 'Evento').', '.$p->prenotazione?->nomePagante(),
                $p->entro, ScorporoIva::inCentesimi($p->importo)))->all());
    }

    /** @return list<Voce> */
    private function fatture(): array
    {
        $emesse = FatturaEmessa::query()->with('noteCredito')->where('stato', FatturaEmessa::STATO_EMESSA)->whereNull('incassata_il')->get()
            ->filter(fn (FatturaEmessa $f) => $f->isDaSaldare())
            ->map(fn (FatturaEmessa $f) => $this->voce('fatture_emesse', ucfirst($f->etichetta()).' a '.($f->cliente['nome'] ?? ''), $f->scadenza,
                // Una nota di credito da rimborsare esce
                ScorporoIva::inCentesimi($f->daIncassare()) * ($f->tipo === FatturaEmessa::TIPO_NOTA_CREDITO ? -1 : 1)));
        $ricevute = FatturaRicevuta::query()->whereNull('pagata_il')->get()
            ->filter(fn (FatturaRicevuta $f) => $f->daPagare() > 0)
            ->map(fn (FatturaRicevuta $f) => $this->voce('fatture_ricevute', ($f->isNotaCredito() ? 'Nota di credito ' : 'Fattura ').$f->numero.' di '.$f->fornitore, $f->scadenza,
                ScorporoIva::inCentesimi($f->daPagare()) * ($f->isNotaCredito() ? 1 : -1)));

        return [...$emesse->all(), ...$ricevute->all()];
    }

    /**
     * Date future e date arrivate ma non ancora registrate. Quelle registrate
     * sono movimenti, e stanno nel saldo.
     *
     * @param  list<string>  $giroconti
     * @return list<Voce>
     */
    private function ricorrenti(array $giroconti): array
    {
        $crea = fn (MovimentoRicorrente $r, CarbonInterface $data): array => $this->voce('ricorrenti', $r->descrizione, $data,
            ScorporoIva::inCentesimi($r->importo) * ($r->tipo === Movimento::TIPO_ENTRATA ? 1 : -1));
        $voci = [];
        foreach (PropostaMovimento::query()->with('ricorrente')->daRegistrare()->get() as $proposta) {
            if ($proposta->ricorrente !== null && ! in_array($proposta->ricorrente->categoria_id, $giroconti, true)) {
                $voci[] = $crea($proposta->ricorrente, $proposta->data);
            }
        }
        foreach ($this->vociRicorrenti($giroconti) as $ricorrente) {
            foreach ($ricorrente->dateFuture($ricorrente->prossima, $this->fine) as $data) {
                $voci[] = $crea($ricorrente, $data);
            }
        }

        return $voci;
    }

    /**
     * @param  list<string>  $giroconti
     * @return Collection<int, MovimentoRicorrente>
     */
    private function vociRicorrenti(array $giroconti): Collection
    {
        return MovimentoRicorrente::query()->where('attivo', true)->whereDate('prossima', '<=', $this->fine)
            ->where(fn ($q) => $q->whereNull('categoria_id')->orWhereNotIn('categoria_id', $giroconti))->get()->toBase();
    }

    /**
     * Contributo assegnato meno le entrate già registrate, o attese da un
     * movimento ricorrente entro la data del bando, sul suo progetto: il
     * risultato non dipende dal periodo scelto nella pagina. Senza progetto non si sa
     * che cosa è già arrivato: resta fuori dai mesi.
     *
     * @param  list<string>  $giroconti
     * @return list<Voce>
     */
    private function bandi(array $giroconti): array
    {
        $bandi = Bando::query()->where('stato', 'vinto')->where('importo_assegnato', '>', 0)->orderBy('rendiconto_entro')->orderBy('created_at')->get();
        $progetti = $bandi->pluck('progetto_id')->filter()->unique();
        if ($bandi->isEmpty()) {
            return [];
        }
        $incassato = [];
        $aggiungi = function (?string $progetto, int $centesimi) use (&$incassato): void {
            $incassato[(string) $progetto] = ($incassato[(string) $progetto] ?? 0) + $centesimi;
        };
        foreach (Movimento::query()->entrate()->whereIn('progetto_id', $progetti)->groupBy('progetto_id')
            ->selectRaw('progetto_id, SUM(importo) as totale')->toBase()->pluck('totale', 'progetto_id') as $progetto => $totale) {
            $aggiungi((string) $progetto, ScorporoIva::inCentesimi($totale));
        }
        $ricorrenti = $this->vociRicorrenti($giroconti)->where('tipo', Movimento::TIPO_ENTRATA);
        $attese = fn (Bando $b): int => $b->rendiconto_entro === null ? 0 : (int) $ricorrenti->where('progetto_id', $b->progetto_id)
            ->sum(fn (MovimentoRicorrente $r): int => ScorporoIva::inCentesimi($r->importo) * count($r->dateFuture($r->prossima, $b->rendiconto_entro)));
        foreach (PropostaMovimento::query()->with('ricorrente')->daRegistrare()->get() as $proposta) {
            if ($proposta->ricorrente?->tipo === Movimento::TIPO_ENTRATA) {
                $aggiungi($proposta->ricorrente->progetto_id, ScorporoIva::inCentesimi($proposta->ricorrente->importo));
            }
        }

        $voci = [];
        foreach ($bandi as $bando) {
            $assegnato = ScorporoIva::inCentesimi($bando->importo_assegnato);
            // Due bandi sullo stesso progetto si dividono le stesse entrate
            $arrivato = $bando->progetto_id === null ? 0 : min($assegnato, max(0, ($incassato[$bando->progetto_id] ?? 0) + $attese($bando)));
            $aggiungi($bando->progetto_id, -$arrivato);
            if ($assegnato > $arrivato) {
                $certa = $bando->progetto_id !== null && $bando->rendicontato_il === null;
                $voci[] = $this->voce('bandi', $bando->titolo.' ('.$bando->ente.')'.($bando->progetto_id === null ? ', senza progetto: controlla quanto è già arrivato' : ''), $certa ? $bando->rendiconto_entro : null, $assegnato - $arrivato, $assegnato);
            }
        }

        return $voci;
    }

    /** @return list<Voce> */
    private function donazioni(): array
    {
        $voci = [];
        foreach (DonazioneRicorrente::query()->where('stato', DonazioneRicorrente::STATO_ATTIVA)->withMax('donazioni', 'pagata_at')->get() as $donazione) {
            $ultima = $donazione->getAttribute('donazioni_max_pagata_at');
            // Stripe addebita nel giorno in cui è cominciata; qualche giorno di scarto non è un addebito nuovo
            $dopo = $ultima === null ? null : Carbon::parse($ultima)->addDays(10);
            $passo = $donazione->frequenza === 'year' ? 12 : 1;
            $inizio = Carbon::parse(OraItaliana::di($donazione->created_at ?? now())->toDateString());
            for ($i = 1; ($data = $inizio->copy()->addMonthsNoOverflow($passo * $i))->lte($this->fine); $i++) {
                if ($data->gte($this->oggi) && ($dopo === null || $data->gt($dopo))) {
                    $voci[] = $this->voce('donazioni', $donazione->anonimo ? 'Donazione anonima' : 'Donazione di '.$donazione->donatore_nome, $data, ScorporoIva::inCentesimi($donazione->importo));
                }
            }
        }

        return $voci;
    }

    /**
     * Movimenti scritti con una data che deve ancora arrivare, sui conti del saldo.
     *
     * @param  list<string>  $conti
     * @param  list<string>  $giroconti
     * @return list<Voce>
     */
    private function registrati(array $conti, array $giroconti): array
    {
        return array_values(Movimento::query()->whereIn('conto_id', $conti)
            ->where(fn ($q) => $q->whereNull('categoria_id')->orWhereNotIn('categoria_id', $giroconti))
            ->whereDate('data', '>', $this->oggi)->whereDate('data', '<=', $this->fine)
            ->get()->map(fn (Movimento $m) => $this->voce('registrati', $m->descrizione ?: 'Movimento senza descrizione', $m->data, ScorporoIva::inCentesimi($m->importoConSegno())))->all());
    }

    /**
     * Rimborsi approvati, rimborsi degli eventi e compensi liquidati non hanno una scadenza: sono da
     * pagare adesso.
     *
     * @return list<Voce>
     */
    private function daPagare(): array
    {
        $rimborsi = RimborsoSpese::query()->with('socio')->where('stato', RimborsoSpese::STATO_APPROVATO)->get()
            ->map(fn (RimborsoSpese $r) => $this->voce('rimborsi', $r->descrizione.', '.$r->socio?->nome_completo, $this->oggi, -ScorporoIva::inCentesimi($r->totale)));
        $compensi = CompensoIstruttore::query()->with(['istruttore' => fn ($q) => $q->withTrashed()])->whereNull('data_pagamento')->where('importo_totale', '>', 0)->get()
            ->map(fn (CompensoIstruttore $c) => $this->voce('compensi', 'Compenso di '.$c->istruttore?->nome_completo.' fino al '.$c->periodo_al->format('d/m/Y'), $this->oggi, -ScorporoIva::inCentesimi($c->importo_totale)));

        $eventi = RimborsoPrenotazione::query()->with(['evento', 'prenotazione.account', 'prenotazione.socioTutelato'])->daFare()->get()
            ->map(fn (RimborsoPrenotazione $r) => $this->voce('rimborsi_eventi', ($r->evento->titolo ?? 'Evento').', '.$r->prenotazione?->nomePagante(), $this->oggi, -ScorporoIva::inCentesimi($r->importo)));

        return [...$rimborsi->all(), ...$eventi->all(), ...$compensi->all()];
    }

    /** @return Voce */
    private function voce(string $fonte, string $descrizione, ?CarbonInterface $data, int $centesimi, ?int $pieno = null): array
    {
        return ['fonte' => $fonte, 'descrizione' => trim($descrizione, ' ,'), 'data' => $data === null ? null : Carbon::parse($data->toDateString()), 'centesimi' => $centesimi, 'pieno' => $pieno ?? $centesimi, 'numero' => 1];
    }

    /**
     * Una riga sola per ogni fonte riservata, con quante voci comprende.
     *
     * @param  list<Voce>  $voci
     * @param  list<string>  $riservate
     * @return list<Voce>
     */
    private function riserva(array $voci, array $riservate): array
    {
        $chiuse = [];
        $aperte = [];
        foreach ($voci as $voce) {
            if (! in_array($voce['fonte'], $riservate, true)) {
                $aperte[] = $voce;

                continue;
            }
            // Entrate e uscite non si compensano: la somma del mese deve tornare
            $chiave = $voce['fonte'].($voce['centesimi'] < 0 ? '-' : '+');
            $chiuse[$chiave] ??= ['descrizione' => self::FONTI[$voce['fonte']], 'data' => null, 'centesimi' => 0, 'pieno' => 0, 'numero' => 0] + $voce;
            $chiuse[$chiave]['centesimi'] += $voce['centesimi'];
            $chiuse[$chiave]['pieno'] += $voce['pieno'];
            $chiuse[$chiave]['numero']++;
        }

        return [...$aperte, ...array_values($chiuse)];
    }
}
