<?php

namespace App\Services\Economia;

use App\Http\Controllers\AllegatiController;
use App\Jobs\PreparaEsportazione;
use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Conto;
use App\Models\Esercizio;
use App\Models\Esportazione;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\RigaBanca;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Esportazione\EsportaAssociazione;
use App\Services\Esportazione\ParteZip;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Support\CellaSicura;
use App\Support\ContestoDiSistema;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/**
 * Il fascicolo contabile di un esercizio, per il revisore o il consulente.
 * Usa la coda, i file e la scadenza dell'archivio completo (EsportaAssociazione).
 *
 * Ogni giro lavora con l'identità di chi l'ha chiesto, così policy e filtri
 * decidono da soli cosa entra: nel fascicolo c'è solo ciò che quella persona
 * vede già nelle pagine.
 */
class FascicoloEsercizio
{
    /** I passi, nell'ordine; ognuno riscrive da capo i suoi file. */
    private const PASSI = ['prima-nota', 'rendiconto', 'conti', 'banca', 'fatture-emesse', 'fatture-ricevute', 'compensi', 'elenco'];

    private const SECONDI_PER_GIRO = 40;

    /** Fatture trasformate in PDF a ogni passo. */
    private const PDF_PER_PASSO = 20;

    public function __construct(
        private readonly EsportaAssociazione $archivi,
        private readonly ParteZip $zip,
        private readonly GiustificativiAnno $giustificativi,
        private readonly SaldiConti $saldi,
        private readonly PdfContabili $pdf,
    ) {}

    /** @param  'D'|'E'  $modello */
    public function avvia(Associazione $associazione, Utente $utente, int $anno, string $modello): Esportazione
    {
        $esportazione = DB::transaction(function () use ($associazione, $utente, $anno, $modello): Esportazione {
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            if (Esportazione::query()->where('associazione_id', $associazione->id)->where('tipo', Esportazione::FASCICOLO)->inPreparazione()->exists()) {
                throw ValidationException::withMessages(['anno' => 'C\'è già un fascicolo in preparazione.']);
            }

            return Esportazione::query()->create([
                'associazione_id' => $associazione->id, 'utente_id' => $utente->id, 'richiesta_da' => $utente->nome_completo, 'stato' => 'in_coda',
                'tipo' => Esportazione::FASCICOLO, 'anno' => $anno,
                'avanzamento' => ['vede' => $this->vede($utente), 'modello' => $modello, 'fatti' => [], 'pdf' => 0, 'file' => null],
            ]);
        });
        PreparaEsportazione::dispatch($esportazione->id)->onQueue(StampaMassivaInCoda::CODA);

        return $esportazione;
    }

    /**
     * Le parti del fascicolo che non tutti vedono.
     *
     * @return list<string>
     */
    public function vede(Utente $utente): array
    {
        return [
            ...($utente->can('viewAny', CompensoIstruttore::class) ? ['compensi'] : []),
            ...($utente->vedeRecapiti() ? ['recapiti'] : []),
        ];
    }

    /** Può ancora averlo: stessi permessi di quando l'ha chiesto, o di più. */
    public function consentito(Esportazione $esportazione, Utente $utente): bool
    {
        return $utente->puoEntrare() && $utente->can('viewAny', RendicontoCassa::class)
            && array_diff($esportazione->avanzamento['vede'] ?? [], $this->vede($utente)) === [];
    }

    /** Fa un pezzo di lavoro. Vero quando il fascicolo è pronto. */
    public function prosegui(Esportazione $esportazione): bool
    {
        $utente = $esportazione->utente;
        if ($utente === null) {
            $this->archivi->fallita($esportazione);

            return true;
        }

        return ContestoDiSistema::esegui(function () use ($esportazione, $utente): bool {
            Auth::guard('web')->setUser($utente);
            session(['associazione_id' => $esportazione->associazione_id]);
            if (! $this->consentito($esportazione, $utente)) {
                $this->archivi->fallita($esportazione);

                return true;
            }

            $inizio = microtime(true);
            $esportazione->update(['stato' => 'in_corso']);
            while (! $this->passo($esportazione, $utente)) {
                if (microtime(true) - $inizio > self::SECONDI_PER_GIRO) {
                    return false;
                }
            }
            $this->archivi->pronta($esportazione);

            return true;
        });
    }

    private function passo(Esportazione $esportazione, Utente $utente): bool
    {
        $stato = $esportazione->avanzamento ?? [];
        $restano = array_values(array_diff(self::PASSI, $stato['fatti']));
        if ($restano !== []) {
            $associazione = $esportazione->associazione()->firstOrFail();
            [$dal, $al] = CalendarioEsercizi::per($associazione)->giorni((int) $esportazione->anno);
            foreach (['csv', 'pdf', 'elenco', 'dati'] as $cartella) {
                $this->disco()->makeDirectory($esportazione->cartella().'/'.$cartella);
            }
            $finito = match ($restano[0]) {
                'prima-nota' => $this->primaNota($esportazione, $utente, $dal, $al),
                'rendiconto' => $this->rendiconto($esportazione, $associazione),
                'conti' => $this->conti($esportazione, $dal, $al),
                'banca' => $this->banca($esportazione, $dal, $al),
                'fatture-emesse' => $this->fattureEmesse($esportazione, $associazione, $dal, $al, $stato),
                'fatture-ricevute' => $this->fattureRicevute($esportazione, $dal, $al),
                'compensi' => $this->compensi($esportazione, $dal, $al),
                default => $this->elenco($esportazione, $stato),
            };
            if ($finito) {
                $stato['fatti'][] = $restano[0];
            }
            $esportazione->avanzamento = $stato;
            $esportazione->save();

            return false;
        }

        $parti = $esportazione->parti ?? [];
        $da = (int) array_sum(array_column($parti, 'file'));
        if ($parti !== [] && $da >= $stato['file']) {
            return true;
        }
        $cartella = $this->disco()->path($esportazione->cartella());
        $parti[] = $this->zip->crea($cartella, $cartella.'/dati/elenco.jsonl', count($parti) + 1, $da, function (ZipArchive $zip) use ($esportazione): void {
            $zip->addFromString('LEGGIMI.txt', $this->leggimi($esportazione));
            foreach ($this->disco()->files($esportazione->cartella().'/csv') as $file) {
                $zip->addFile($this->disco()->path($file), basename($file));
            }
        });
        $esportazione->parti = $parti;
        $esportazione->save();

        return false;
    }

    private function primaNota(Esportazione $esportazione, Utente $utente, string $dal, string $al): bool
    {
        $allegati = $this->apri($esportazione, 'elenco/giustificativi.jsonl');
        $righe = function () use ($utente, $dal, $al, $allegati): iterable {
            $progressivo = 0.0;
            foreach ($this->giustificativi->movimenti($dal, $al, $utente) as $numero => ['movimento' => $movimento, 'file' => $file]) {
                $progressivo = round($progressivo + $movimento->importoConSegno(), 2);
                foreach ($file as $uno) {
                    if ($uno['percorso'] !== null) {
                        $this->aggiungi($allegati, $uno['disco'], $uno['percorso'], 'giustificativi/'.$uno['nome']);
                    }
                }
                $entrata = $movimento->tipo === Movimento::TIPO_ENTRATA;
                yield [
                    $numero, $movimento->data->format('d/m/Y'), $movimento->categoria?->nome, $movimento->descrizione, $movimento->naturaEffettiva(), $movimento->metodo, $movimento->conto?->nome,
                    $entrata ? $this->importo($movimento->importo) : '', $entrata ? '' : $this->importo($movimento->importo), $this->importo($progressivo),
                    $movimento->etichettaIva(), $movimento->haIva() ? $this->importo($movimento->imposta) : '', implode(' | ', array_column($file, 'nome')),
                ];
            }
        };
        $this->csv($esportazione, 'prima-nota', ['Numero', 'Data', 'Categoria', 'Descrizione', 'Natura', 'Metodo', 'Conto', 'Entrata', 'Uscita', 'Progressivo dell\'esercizio', 'IVA', 'Imposta', 'Giustificativi'], $righe());
        fclose($allegati);

        return true;
    }

    private function rendiconto(Esportazione $esportazione, Associazione $associazione): bool
    {
        $modello = ($esportazione->avanzamento['modello'] ?? 'D') === 'E' ? 'E' : 'D';
        $percorso = $esportazione->cartella().'/pdf/rendiconto.pdf';
        $this->disco()->put($percorso, $this->pdf->rendiconto($associazione, (int) $esportazione->anno, $modello)->output());
        $this->elencaPdf($esportazione, 'rendiconto', [$percorso => 'rendiconto.pdf']);

        return true;
    }

    private function conti(Esportazione $esportazione, string $dal, string $al): bool
    {
        foreach (Conto::query()->whereDate('saldo_dal', '<=', $al)->orderBy('nome')->orderBy('id')->get()->values() as $i => $conto) {
            $estratto = $this->saldi->estratto($conto, $dal, $al);
            $this->csv($esportazione, sprintf('conto-%02d-%s', $i + 1, Str::limit(Str::slug($conto->nome), 40, '')), ['Data', 'Descrizione', 'Importo', 'Saldo'], [
                [max($conto->saldo_dal, Carbon::parse($dal))->format('d/m/Y'), 'Saldo iniziale', '', $this->importo($estratto['iniziale'])],
                ...array_map(fn (array $riga): array => [$riga['data']->format('d/m/Y'), $riga['descrizione'], $this->importo($riga['importo']), $this->importo($riga['saldo'])], $estratto['righe']),
            ]);
        }

        return true;
    }

    private function banca(Esportazione $esportazione, string $dal, string $al): bool
    {
        $righe = RigaBanca::query()->with(['movimento', 'conto' => fn ($q) => $q->withoutGlobalScope('sede')])->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al)->orderBy('data')->orderBy('id')->lazy(500);
        $this->csv($esportazione, 'estratto-banca', ['Data', 'Importo', 'Descrizione della banca', 'Stato', 'Movimento abbinato', 'Conto'], $righe->map(fn (RigaBanca $r): array => [
            $r->data->format('d/m/Y'), $this->importo($r->importo), $r->descrizione, RigaBanca::STATI[$r->stato] ?? $r->stato, $r->movimento?->descrizione, $r->conto?->nome,
        ]));

        return true;
    }

    /** @param  array<string, mixed>  $stato */
    private function fattureEmesse(Esportazione $esportazione, Associazione $associazione, string $dal, string $al, array &$stato): bool
    {
        $recapiti = in_array('recapiti', $stato['vede'], true);
        $query = fn () => FatturaEmessa::query()->where('stato', FatturaEmessa::STATO_EMESSA)->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al)->orderBy('data')->orderBy('id');
        if ($stato['pdf'] === 0) {
            $this->csv($esportazione, 'fatture-emesse', ['Numero', 'Data', 'Tipo', 'Cliente', 'Partita IVA', ...($recapiti ? ['Codice fiscale'] : []), 'Imponibile', 'Imposta', 'Totale', 'Incassata il'], $query()->lazy(500)->map(fn (FatturaEmessa $f): array => [
                $f->numeroCompleto(), $f->data->format('d/m/Y'), FatturaEmessa::TIPI[$f->tipo] ?? $f->tipo, $f->cliente['nome'] ?? '', $f->cliente['partita_iva'] ?? '', ...($recapiti ? [$f->cliente['codice_fiscale'] ?? ''] : []),
                $this->importo($f->imponibile), $this->importo($f->imposta), $this->importo($f->totale), $f->incassata_il?->format('d/m/Y'),
            ]));
        }
        $fatture = $query()->offset($stato['pdf'])->limit(self::PDF_PER_PASSO)->get();
        foreach ($fatture as $fattura) {
            $nome = 'fattura-emessa-'.$fattura->anno.'-'.sprintf('%04d', (int) $fattura->numero);
            $this->disco()->put($esportazione->cartella().'/pdf/'.$nome.'.pdf', $this->pdf->fattura($associazione, $fattura, $recapiti)->output());
            if ($recapiti && $fattura->xml !== null) {
                $this->disco()->put($esportazione->cartella().'/pdf/'.$nome.'.xml', $fattura->xml);
            }
        }
        $stato['pdf'] += $fatture->count();

        return $fatture->count() < self::PDF_PER_PASSO;
    }

    private function fattureRicevute(Esportazione $esportazione, string $dal, string $al): bool
    {
        // Pagate nell'esercizio: i file sono già fra i giustificativi del movimento
        $tra = Movimento::query()->delPeriodo($dal, $al)->where('origine_type', (new FatturaRicevuta)->getMorphClass())->select('origine_id');
        $giaMessi = FatturaRicevuta::query()->whereIn('id', $tra)->pluck('id')->flip();
        $allegati = $this->apri($esportazione, 'elenco/fatture-ricevute.jsonl');
        $righe = function () use ($dal, $al, $giaMessi, $allegati): iterable {
            foreach (FatturaRicevuta::query()->with('media')->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al)->orderBy('data')->orderBy('id')->lazy(500) as $n => $f) {
                $nomi = [];
                foreach ($giaMessi->has($f->id) ? [] : $f->getMedia(Verbale::COLLEZIONE_ALLEGATI) as $media) {
                    if (! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
                        $nomi[] = 'file mancante: '.AllegatiController::nomeAllegato($media);

                        continue;
                    }
                    $estensione = Str::lower(pathinfo((string) $media->file_name, PATHINFO_EXTENSION));
                    $nome = sprintf('fatture-ricevute/%s_%04d-%d_%s%s', $f->data->format('Y-m-d'), $n + 1, count($nomi) + 1, Str::limit(Str::slug($f->fornitore), 60, ''), $estensione !== '' ? '.'.$estensione : '');
                    $this->aggiungi($allegati, $media->disk, $media->getPathRelativeToRoot(), $nome);
                    $nomi[] = $nome;
                }
                yield [
                    $f->numero, $f->data->format('d/m/Y'), $f->isNotaCredito() ? 'Nota di credito' : 'Fattura', $f->fornitore, $f->descrizione,
                    $this->importo($f->imposta), $this->importo($f->totale), $this->importo($f->ritenuta), $f->scadenza?->format('d/m/Y'), $f->pagata_il?->format('d/m/Y'),
                    $giaMessi->has($f->id) && $f->getMedia(Verbale::COLLEZIONE_ALLEGATI)->isNotEmpty() ? 'con il movimento, in giustificativi' : implode(' | ', $nomi),
                ];
            }
        };
        $this->csv($esportazione, 'fatture-ricevute', ['Numero', 'Data', 'Tipo', 'Fornitore', 'Descrizione', 'Imposta', 'Totale', 'Ritenuta', 'Scadenza', 'Pagata il', 'File'], $righe());
        fclose($allegati);

        return true;
    }

    /** Pagati nell'esercizio, o maturati e ancora da pagare. */
    private function compensi(Esportazione $esportazione, string $dal, string $al): bool
    {
        $vede = $esportazione->avanzamento['vede'] ?? [];
        if (! in_array('compensi', $vede, true)) {
            return true;
        }
        $recapiti = in_array('recapiti', $vede, true);
        $compensi = CompensoIstruttore::query()->with(['istruttore' => fn ($q) => $q->withTrashed()])
            ->where(fn ($q) => $q
                ->where(fn ($p) => $p->whereDate('data_pagamento', '>=', $dal)->whereDate('data_pagamento', '<=', $al))
                ->orWhere(fn ($p) => $p->whereNull('data_pagamento')->whereDate('periodo_al', '>=', $dal)->whereDate('periodo_al', '<=', $al)))
            ->orderBy('periodo_al')->orderBy('id')->lazy(500);
        $this->csv($esportazione, 'compensi', ['Nome', ...($recapiti ? ['Codice fiscale'] : []), 'Dal', 'Al', 'Ore', 'Importo', 'Pagato il', 'Metodo'], $compensi->map(fn (CompensoIstruttore $c): array => [
            $c->istruttore?->nome_completo, ...($recapiti ? [$c->istruttore?->codice_fiscale] : []), $c->periodo_dal->format('d/m/Y'), $c->periodo_al->format('d/m/Y'),
            $this->importo($c->ore_totali), $this->importo($c->importo_totale), $c->data_pagamento?->format('d/m/Y'), $c->etichettaMetodo(),
        ]));

        return true;
    }

    /**
     * Un elenco solo dai pezzi, con i PDF delle fatture emesse.
     *
     * @param  array<string, mixed>  $stato
     */
    private function elenco(Esportazione $esportazione, array &$stato): bool
    {
        $fatture = [];
        foreach ($this->disco()->files($esportazione->cartella().'/pdf') as $file) {
            if (str_starts_with(basename($file), 'fattura-emessa-')) {
                $fatture[$file] = 'fatture-emesse/'.Str::after(basename($file), 'fattura-emessa-');
            }
        }
        $this->elencaPdf($esportazione, 'fatture-emesse', $fatture);

        $tutti = $this->apri($esportazione, 'dati/elenco.jsonl');
        $quanti = 0;
        foreach ($this->disco()->files($esportazione->cartella().'/elenco') as $pezzo) {
            $righe = fopen($this->disco()->path($pezzo), 'r');
            while ($righe !== false && ($riga = fgets($righe)) !== false) {
                fwrite($tutti, $riga);
                $quanti++;
            }
            if ($righe !== false) {
                fclose($righe);
            }
        }
        fclose($tutti);
        $stato['file'] = $quanti;

        return true;
    }

    /** @param  array<string, string>  $file  percorso => nome nello ZIP */
    private function elencaPdf(Esportazione $esportazione, string $pezzo, array $file): void
    {
        $elenco = $this->apri($esportazione, "elenco/{$pezzo}.jsonl");
        foreach ($file as $percorso => $nome) {
            $this->aggiungi($elenco, 'local', $percorso, $nome);
        }
        fclose($elenco);
    }

    /** @param  resource  $elenco */
    private function aggiungi($elenco, string $disco, string $percorso, string $nome): void
    {
        fwrite($elenco, json_encode(['disco' => $disco, 'percorso' => $percorso, 'nome' => $nome], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    /**
     * @param  list<string>  $colonne
     * @param  iterable<int, array<int, mixed>>  $righe
     */
    private function csv(Esportazione $esportazione, string $nome, array $colonne, iterable $righe): void
    {
        $file = $this->apri($esportazione, "csv/{$nome}.csv");
        fwrite($file, "\xEF\xBB\xBF");
        fputcsv($file, $colonne, ';', '"', '');
        foreach ($righe as $riga) {
            fputcsv($file, CellaSicura::riga($riga), ';', '"', '');
        }
        fclose($file);
    }

    private function importo(mixed $valore): string
    {
        return number_format((float) $valore, 2, ',', '');
    }

    private function leggimi(Esportazione $esportazione): string
    {
        $associazione = $esportazione->associazione()->firstOrFail();
        $calendario = CalendarioEsercizi::per($associazione);
        $anno = (int) $esportazione->anno;
        $vede = $esportazione->avanzamento['vede'] ?? [];
        $stato = match (true) {
            ! $calendario->finito($anno) => 'Attenzione: l\'esercizio non è ancora finito, i dati sono provvisori.',
            Esercizio::chiusoIl($associazione->id, $calendario->al($anno)) === null => 'Attenzione: l\'esercizio non è ancora chiuso, i dati possono cambiare.',
            default => 'L\'esercizio è chiuso.',
        };

        return implode("\r\n", [
            'Fascicolo del '.$calendario->etichetta($anno).' di '.$associazione->nome.', '.$calendario->periodo($anno).'.',
            'Preparato il '.now('Europe/Rome')->format('d/m/Y H:i').' per '.$esportazione->richiesta_da.'.',
            $stato,
            '',
            'rendiconto.pdf         rendiconto per cassa, modello '.($esportazione->avanzamento['modello'] ?? 'D'),
            'prima-nota.csv         tutti i movimenti, con il numero usato nei nomi dei giustificativi',
            'conto-*.csv            movimenti e saldo di ogni conto e cassa',
            'estratto-banca.csv     righe importate dalla banca e movimento abbinato',
            'fatture-emesse.csv     fatture e note di credito emesse; i documenti sono in fatture-emesse/',
            'fatture-ricevute.csv   fatture dei fornitori; i file di quelle non pagate nell\'esercizio sono in fatture-ricevute/',
            ...(in_array('compensi', $vede, true) ? ['compensi.csv           compensi pagati nell\'esercizio o ancora da pagare'] : []),
            'giustificativi/        file allegati ai movimenti, alle fatture e ai rimborsi',
            '',
            'Se i file sono tanti continuano nelle altre parti.',
            'Contiene dati personali: conservalo in un posto sicuro e cancellalo quando non serve più.',
            ...(in_array('compensi', $vede, true) ? [] : ['Mancano i compensi: chi ha chiesto il fascicolo non può vederli.']),
            ...(in_array('recapiti', $vede, true) ? [] : ['Mancano codici fiscali e indirizzi negli elenchi e nelle fatture emesse: chi ha chiesto il fascicolo non li vede. I giustificativi sono i documenti originali.']),
        ])."\r\n";
    }

    /** @return resource */
    private function apri(Esportazione $esportazione, string $nome)
    {
        $file = fopen($this->disco()->path($esportazione->cartella().'/'.$nome), 'w');
        if ($file === false) {
            throw new RuntimeException('Impossibile scrivere il fascicolo: controlla lo spazio su disco e i permessi.');
        }

        return $file;
    }

    private function disco(): Filesystem
    {
        return Storage::disk('local');
    }
}
