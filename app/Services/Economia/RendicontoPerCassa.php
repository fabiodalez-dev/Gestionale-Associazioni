<?php

namespace App\Services\Economia;

use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Support\ScorporoIva;
use App\Support\SoglieDiLegge;
use App\Support\VociRendiconto;

/**
 * Rendiconto per cassa di un esercizio (CalendarioEsercizi: l'anno è quello
 * in cui finisce, di norma l'anno solare), a confronto con il precedente:
 * Modello D (per voce) ed E (per sezione). Somma i movimenti di prima nota
 * secondo la voce della loro categoria, in centesimi interi.
 *
 * I movimenti senza categoria, o in una categoria senza voce, non entrano
 * nel rendiconto: daClassificare() li conta, così la pagina e il PDF lo
 * dicono invece di mostrare un totale incompleto come se fosse giusto.
 */
class RendicontoPerCassa
{
    /** @var array<int, array<string, int>> anno => "tipo|voce" => centesimi */
    private array $importi = [];

    /** @var array<int, array{numero: int, entrate: int, uscite: int}> */
    private array $daClassificare = [];

    /** @var array<int, array{saldo_cassa: string|null, saldo_banca: string|null}> */
    private array $saldi = [];

    private ?string $annotazioni = null;

    public readonly CalendarioEsercizi $calendario;

    public function __construct(public readonly int $anno, ?CalendarioEsercizi $calendario = null)
    {
        $this->calendario = $calendario ?? CalendarioEsercizi::delTenant();
        $approvato = $this->carica($anno);

        // Con l'esercizio chiuso anche la colonna dell'anno prima resta quella approvata
        if (isset($approvato['precedente'])) {
            $this->importi[$anno - 1] = $approvato['precedente']['importi'];
            $this->daClassificare[$anno - 1] = $approvato['precedente']['da_classificare'];
            $this->saldi[$anno - 1] = $approvato['precedente']['saldi'];
        } else {
            $this->carica($anno - 1);
        }
    }

    /**
     * Le sezioni A-E e quella degli investimenti, con voci, totali e avanzo.
     *
     * @return array<string, array{nome: string, uscite: array{titolo: string, voci: array<int, array{voce: string, importi: array{float, float}}>, totale: array{float, float}}, entrate: array{titolo: string, voci: array<int, array{voce: string, importi: array{float, float}}>, totale: array{float, float}}, avanzo: array{float, float}}>
     */
    public function sezioni(): array
    {
        $sezioni = [];
        foreach (VociRendiconto::SEZIONI as $codice => $sezione) {
            $sezioni[$codice] = [
                'nome' => $sezione['nome'],
                'uscite' => $this->lato($codice, Movimento::TIPO_USCITA),
                'entrate' => $this->lato($codice, Movimento::TIPO_ENTRATA),
                'avanzo' => $this->perAnno(fn (int $a) => $this->totaleSezione($a, $codice, Movimento::TIPO_ENTRATA)
                    - $this->totaleSezione($a, $codice, Movimento::TIPO_USCITA)),
            ];
        }

        return $sezioni;
    }

    /**
     * Totali e risultati del modello, ognuno come [anno, anno precedente].
     *
     * @return array{uscite: array{float, float}, entrate: array{float, float}, prima_imposte: array{float, float}, imposte: array{float, float}, gestione: array{float, float}, imposte_investimenti: array{float, float}, investimenti: array{float, float}, complessivo: array{float, float}}
     */
    public function totali(): array
    {
        return [
            'uscite' => $this->perAnno(fn (int $a) => $this->gestione($a, Movimento::TIPO_USCITA)),
            'entrate' => $this->perAnno(fn (int $a) => $this->gestione($a, Movimento::TIPO_ENTRATA)),
            'prima_imposte' => $this->perAnno(fn (int $a) => $this->gestione($a, Movimento::TIPO_ENTRATA) - $this->gestione($a, Movimento::TIPO_USCITA)),
            'imposte' => $this->perAnno(fn (int $a) => $this->importo($a, Movimento::TIPO_USCITA, VociRendiconto::IMPOSTE)),
            'gestione' => $this->perAnno(fn (int $a) => $this->avanzoGestione($a)),
            'imposte_investimenti' => $this->perAnno(fn (int $a) => $this->importo($a, Movimento::TIPO_USCITA, VociRendiconto::IMPOSTE_INVESTIMENTI)),
            'investimenti' => $this->perAnno(fn (int $a) => $this->avanzoInvestimenti($a)),
            'complessivo' => $this->perAnno(fn (int $a) => $this->avanzoGestione($a) + $this->avanzoInvestimenti($a)),
        ];
    }

    /**
     * Saldi dell'ultimo giorno dell'esercizio, null se non inseriti.
     *
     * @return array{cassa: array{float|null, float|null}, banca: array{float|null, float|null}}
     */
    public function disponibilita(): array
    {
        $saldo = fn (int $a, string $campo): ?float => $this->saldi[$a][$campo] === null ? null : (float) $this->saldi[$a][$campo];

        return [
            'cassa' => [$saldo($this->anno, 'saldo_cassa'), $saldo($this->anno - 1, 'saldo_cassa')],
            'banca' => [$saldo($this->anno, 'saldo_banca'), $saldo($this->anno - 1, 'saldo_banca')],
        ];
    }

    /**
     * Quadratura: variazione di cassa e banca nell'anno meno avanzo
     * complessivo. Zero se tutto torna, null se manca uno dei saldi.
     */
    public function differenza(): ?float
    {
        ['cassa' => $cassa, 'banca' => $banca] = $this->disponibilita();
        if (in_array(null, [...$cassa, ...$banca], true)) {
            return null;
        }

        $variazione = ScorporoIva::inCentesimi($cassa[0]) + ScorporoIva::inCentesimi($banca[0])
            - ScorporoIva::inCentesimi($cassa[1]) - ScorporoIva::inCentesimi($banca[1]);

        return ($variazione - $this->avanzoGestione($this->anno) - $this->avanzoInvestimenti($this->anno)) / 100.0;
    }

    /**
     * Movimenti fuori dal rendiconto perché senza voce, per anno.
     *
     * @return array{numero: int, entrate: float, uscite: float}
     */
    public function daClassificare(?int $anno = null): array
    {
        $dati = $this->daClassificare[$anno ?? $this->anno];

        return ['numero' => $dati['numero'], 'entrate' => $dati['entrate'] / 100.0, 'uscite' => $dati['uscite'] / 100.0];
    }

    /**
     * Entrate da confrontare con i limiti di legge: quelle dell'esercizio
     * precedente (DM 5 marzo 2020), senza disinvestimenti e finanziamenti, ma
     * con quelle ancora da classificare.
     */
    public function entratePerLimiti(): float
    {
        return $this->entrate($this->anno - 1);
    }

    /** Entrate della gestione di uno dei due anni, con quelle da classificare. */
    public function entrate(int $anno): float
    {
        return ($this->gestione($anno, Movimento::TIPO_ENTRATA) + $this->daClassificare[$anno]['entrate']) / 100.0;
    }

    /**
     * Modello di cui le entrate superano il limite, a partire da
     * quello scelto: oltre 300.000 euro (60.000 con la personalità giuridica)
     * non basta nemmeno il D.
     */
    public function limiteSuperato(string $modello, bool $personalitaGiuridica = false): ?string
    {
        return match (true) {
            $this->entratePerLimiti() > ($personalitaGiuridica ? SoglieDiLegge::RENDICONTO_AGGREGATO : SoglieDiLegge::RENDICONTO_CASSA) => 'D',
            $modello === 'E' && $this->entratePerLimiti() > SoglieDiLegge::RENDICONTO_AGGREGATO => 'E',
            default => null,
        };
    }

    public function annotazioni(): ?string
    {
        return $this->annotazioni;
    }

    /**
     * Importi per voce da conservare alla chiusura dell'esercizio, con la
     * colonna di confronto e i suoi saldi.
     *
     * @return array{importi: array<string, int>, da_classificare: array{numero: int, entrate: int, uscite: int}, precedente: array{importi: array<string, int>, da_classificare: array{numero: int, entrate: int, uscite: int}, saldi: array{saldo_cassa: string|null, saldo_banca: string|null}}}
     */
    public function daConservare(): array
    {
        return [
            'importi' => $this->importi[$this->anno],
            'da_classificare' => $this->daClassificare[$this->anno],
            'precedente' => [
                'importi' => $this->importi[$this->anno - 1],
                'da_classificare' => $this->daClassificare[$this->anno - 1],
                'saldi' => $this->saldi[$this->anno - 1],
            ],
        ];
    }

    /** @return array<string, mixed>|null il rendiconto approvato, se l'esercizio è chiuso */
    private function carica(int $anno): ?array
    {
        $dati = RendicontoCassa::query()->where('anno', $anno)->first();
        $this->saldi[$anno] = ['saldo_cassa' => $dati?->saldo_cassa, 'saldo_banca' => $dati?->saldo_banca];
        if ($anno === $this->anno) {
            $this->annotazioni = $dati?->annotazioni;
        }

        [$dal, $al] = $this->calendario->giorni($anno);

        // Esercizio chiuso: valgono gli importi approvati
        $chiuso = Esercizio::query()->chiusi()->whereDate('dal', $dal)->whereDate('al', $al)->first();
        if ($chiuso !== null) {
            $this->importi[$anno] = $chiuso->rendiconto['importi'];
            $this->daClassificare[$anno] = $chiuso->rendiconto['da_classificare'];

            return $chiuso->rendiconto;
        }

        $this->importi[$anno] = [];
        $this->daClassificare[$anno] = ['numero' => 0, 'entrate' => 0, 'uscite' => 0];

        $righe = Movimento::query()
            ->leftJoin('categorie_movimento', 'categorie_movimento.id', '=', 'movimenti.categoria_id')
            ->whereDate('movimenti.data', '>=', $dal)
            ->whereDate('movimenti.data', '<=', $al)
            ->groupBy('movimenti.tipo', 'categorie_movimento.voce_rendiconto')
            ->selectRaw('movimenti.tipo as tipo, categorie_movimento.voce_rendiconto as voce, SUM(movimenti.importo) as totale, COUNT(*) as numero')
            ->toBase()
            ->get();

        foreach ($righe as $riga) {
            $centesimi = ScorporoIva::inCentesimi((string) $riga->totale);

            // Una voce che non esiste per quel tipo vale come mancante
            if (! in_array($riga->voce, VociRendiconto::codici((string) $riga->tipo), true)) {
                $this->daClassificare[$anno]['numero'] += (int) $riga->numero;
                $this->daClassificare[$anno][$riga->tipo === Movimento::TIPO_ENTRATA ? 'entrate' : 'uscite'] += $centesimi;

                continue;
            }

            $this->importi[$anno][$riga->tipo.'|'.$riga->voce] = $centesimi;
        }

        return null;
    }

    /**
     * @return array{titolo: string, voci: array<int, array{voce: string, importi: array{float, float}}>, totale: array{float, float}}
     */
    private function lato(string $sezione, string $tipo): array
    {
        $voci = [];
        foreach (VociRendiconto::voci($sezione, $tipo) as $numero => $voce) {
            $voci[$numero] = [
                'voce' => $voce,
                'importi' => $this->perAnno(fn (int $a) => $this->importo($a, $tipo, $sezione.'.'.$numero)),
            ];
        }

        return [
            'titolo' => VociRendiconto::SEZIONI[$sezione][$tipo]['titolo'],
            'voci' => $voci,
            'totale' => $this->perAnno(fn (int $a) => $this->totaleSezione($a, $sezione, $tipo)),
        ];
    }

    private function importo(int $anno, string $tipo, string $voce): int
    {
        return $this->importi[$anno][$tipo.'|'.$voce] ?? 0;
    }

    private function totaleSezione(int $anno, string $sezione, string $tipo): int
    {
        return array_sum(array_map(
            fn (int $numero) => $this->importo($anno, $tipo, $sezione.'.'.$numero),
            array_keys(VociRendiconto::voci($sezione, $tipo)),
        ));
    }

    /** Totale delle sezioni A-E (gestione), senza imposte e investimenti. */
    private function gestione(int $anno, string $tipo): int
    {
        $sezioni = array_diff(array_keys(VociRendiconto::SEZIONI), [VociRendiconto::INVESTIMENTI]);

        return array_sum(array_map(fn (string $s) => $this->totaleSezione($anno, $s, $tipo), $sezioni));
    }

    private function avanzoGestione(int $anno): int
    {
        return $this->gestione($anno, Movimento::TIPO_ENTRATA)
            - $this->gestione($anno, Movimento::TIPO_USCITA)
            - $this->importo($anno, Movimento::TIPO_USCITA, VociRendiconto::IMPOSTE);
    }

    private function avanzoInvestimenti(int $anno): int
    {
        return $this->totaleSezione($anno, VociRendiconto::INVESTIMENTI, Movimento::TIPO_ENTRATA)
            - $this->totaleSezione($anno, VociRendiconto::INVESTIMENTI, Movimento::TIPO_USCITA)
            - $this->importo($anno, Movimento::TIPO_USCITA, VociRendiconto::IMPOSTE_INVESTIMENTI);
    }

    /**
     * @param  callable(int): int  $centesimi
     * @return array{float, float}
     */
    private function perAnno(callable $centesimi): array
    {
        return [$centesimi($this->anno) / 100.0, $centesimi($this->anno - 1) / 100.0];
    }
}
