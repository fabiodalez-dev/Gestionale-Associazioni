<?php

namespace App\Http\Controllers\Soci;

use App\Exports\SociExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Soci\StoreSocioRequest;
use App\Http\Requests\Soci\UpdateSocioRequest;
use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\CategoriaSocio;
use App\Models\GruppoDinamico;
use App\Models\PagamentoPrenotazione;
use App\Models\PaymentGatewaySetting;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\SavedFilter;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tag;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\TipoSocio;
use App\Services\ApiV1\AzioniEsterne;
use App\Services\Attestati\AttestatiPartecipazione;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Services\Quote\FiltroQuote;
use App\Services\RegistroAttivita\Annota;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Services\Soci\ColonneElencoSoci;
use App\Services\Soci\EsportaConModello;
use App\Services\Soci\LuoghiNascita;
use App\Services\Soci\RequiredFieldsConfig;
use App\Services\Soci\SociFilter;
use App\Services\Soci\SocioService;
use App\Services\Tessere\AnnoSociale;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SocioController extends Controller
{
    use AuthorizesRequests;

    /** Soci letti per blocco nell'export CSV in streaming. */
    private const EXPORT_BLOCCO = 500;

    public function __construct(private readonly SocioService $socioService) {}

    /**
     * Lista soci con filtri (spec soci §1.8/§1.9), preset salvati (§11),
     * risposta AJAX {count, html} (§1.10) e paginazione (miglioramento legacy).
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->authorize('viewAny', Socio::class);

        $associazione = Associazione::find(Socio::currentAssociazioneId());

        // Caricamento preset (spec §11.2): i parametri del preset sovrascrivono i default
        $params = $request->query();
        $presetCorrente = null;

        if ($request->filled('preset_id')) {
            $presetCorrente = SavedFilter::query()
                ->where('scope', 'soci')
                ->find($request->query('preset_id'));

            if ($presetCorrente !== null) {
                $params = array_merge((array) $presetCorrente->params_json, ['preset_id' => $presetCorrente->id]);
            }
        }

        // Ordine: quello dell'indirizzo, poi quello del preset, poi l'ultimo scelto nel browser (#207)
        $colonne = ColonneElencoSoci::daRichiesta($request);
        $ordine = ColonneElencoSoci::ordineValido($request->query('ordina'));
        $params['ordina'] = $ordine ?? $params['ordina'] ?? $colonne->ordine;

        // Si ricorda solo l'ordine chiesto con un clic: filtri e pagine portano
        // con sé quello in corso, che può venire da un preset
        if ($ordine !== null && $request->boolean('ricorda') && $presetCorrente === null && $ordine !== $colonne->ordine) {
            $colonne->conOrdine($ordine)->ricorda();
        }

        $filter = new SociFilter($params, $associazione);

        $soci = $filter->build()
            ->withExists(['domandeIscrizione as domanda_da_decidere' => fn ($q) => $q->where('stato', RichiestaIscrizione::STATO_IN_ATTESA)])
            ->paginate(25)
            ->appends(array_merge($filter->params(), array_filter(['preset_id' => $presetCorrente?->id])));

        $isSuperAdmin = $request->user()->isSuperAdmin();

        if ($request->boolean('ajax')) {
            return response()->json([
                'count' => $soci->total(),
                'filtri' => $filter->params(),
                'html' => view('soci.partials.lista', [
                    'soci' => $soci,
                    'associazione' => $associazione,
                    'isSuperAdmin' => $isSuperAdmin,
                    'colonne' => $colonne,
                    'filtri' => $filter->params(),
                    'presetCorrente' => $presetCorrente,
                ])->render(),
            ]);
        }

        // Modalità ASD/SSD (issue #83): affiliazioni e stagioni dei tesseramenti sportivi per i filtri
        $asdAttiva = $filter->asdAttiva();
        $annoSociale = AnnoSociale::per($associazione);

        return view('soci.index', [
            'soci' => $soci,
            'asdAttiva' => $asdAttiva,
            'affiliazioniSportive' => $asdAttiva
                ? AffiliazioneSportiva::query()->orderBy('nome')->get(['id', 'nome', 'sigla'])
                : collect(),
            'stagioniSportive' => $asdAttiva
                ? TesseramentoSportivo::query()->distinct()->orderByDesc('stagione')->pluck('stagione')
                    ->mapWithKeys(fn ($stagione) => [(int) $stagione => $annoSociale->etichetta((int) $stagione)])
                : collect(),
            'filtri' => $filter->params(),
            'filtroSoci' => $filter,
            'colonne' => $colonne,
            'associazione' => $associazione,
            'isSuperAdmin' => $isSuperAdmin,
            'sedi' => Sede::query()->orderBy('nome')->get(['id', 'nome']),
            'categorie' => CategoriaSocio::query()->orderBy('nome')->get(['id', 'nome']),
            'gruppi' => GruppoDinamico::query()->orderBy('nome_gruppo')->get(['id', 'nome_gruppo']),
            'templatesTessera' => Tessera::query()->whereNotNull('template_tessera')->distinct()->orderBy('template_tessera')->pluck('template_tessera'),
            'presets' => SavedFilter::query()
                ->where('scope', 'soci')
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $request->user()->id))
                ->orderBy('name')
                ->get(),
            'presetCorrente' => $presetCorrente,
            'pendingCount' => Socio::query()
                ->whereIn('stato', [Socio::STATO_IN_ATTESA, Socio::STATO_IN_ATTESA_DI_PAGAMENTO])
                ->count(),
            'cestinoCount' => Socio::onlyTrashed()->count(),
            'azioniEsterne' => app(AzioniEsterne::class)->disponibili('elenco'),
        ]);
    }

    /** Colonne dell'elenco da mostrare (#207): la scelta resta nel browser. */
    public function colonne(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Socio::class);

        ColonneElencoSoci::daRichiesta($request)
            ->conColonne($request->boolean('ripristina') ? ColonneElencoSoci::INIZIALI : (array) $request->input('colonne', []))
            ->ricorda();

        return redirect()->back(fallback: route('soci.index'));
    }

    public function create(): View
    {
        $this->authorize('create', Socio::class);

        return view('soci.create', $this->datiForm());
    }

    public function store(StoreSocioRequest $request): RedirectResponse
    {
        $this->authorize('create', Socio::class);

        $socio = $this->socioService->crea(
            $request->datiSocio(),
            $request->tagIds(),
            $request->campiPersonalizzati(),
            $request->boolean('genera_tessera', true)
        );

        return redirect()
            ->route('soci.show', $socio)
            ->with('success', "Socio {$socio->nome_completo} creato con successo (n. {$socio->numero_socio}).");
    }

    /**
     * Dettaglio socio con tab anagrafica / quote e tessere / documenti / storico
     * (spec soci §10) + tag e campi personalizzati.
     */
    public function show(Request $request, Socio $socio): View
    {
        $this->authorize('view', $socio);

        // Quote, importi e pagamenti: stesso permesso della pagina delle quote
        $vedeQuote = (bool) auth()->user()?->can('viewAny', Quota::class);

        $socio->load([
            'tipoSocio', 'categoriaSocio', 'sede', 'associazione', 'tags',
            'valoriCampiPersonalizzati.campo',
            'tessere' => fn ($q) => $q->chaperone('socio')->withExists('emailInCoda')->orderByDesc('anno_validita'),
            ...($vedeQuote ? ['quote' => fn ($q) => $q->orderByDesc('anno')] : []),
            'documenti' => fn ($q) => $q->orderByDesc('created_at'),
            'storicoAttivita' => fn ($q) => $q->orderByDesc('data_attivita')->with('utente')
                ->when(! $vedeQuote, fn ($s) => $s->where('tipo_attivita', 'not like', StoricoAttivitaSocio::PREFISSO_PAGAMENTI.'%')),
        ]);

        return view('soci.show', [
            'socio' => $socio,
            'vedeQuote' => $vedeQuote,
            ...($vedeQuote ? $this->datiQuote($request, $socio) : []),
            // Eventi a pagamento, aperti e passati: acconti e saldi non sono quote ma li deve la stessa persona
            'eventiPagati' => $vedeQuote && $request->user()?->can('viewAny', PagamentoPrenotazione::class)
                ? Prenotazione::query()->delSocio($socio)->where('importo_totale', '>', 0)->with(['evento' => fn ($q) => $q->withTrashed(), 'pagamenti', 'rimborsi'])->latest()->limit(100)->get()
                : collect(),
            'attestati' => app(AttestatiPartecipazione::class)->delSocio($socio)->get(),
            // Costo tessera mostrato: override tipo socio, fallback associazione (spec §3.4)
            'costoTessera' => $socio->tipoSocio->costo_tessera ?? $socio->associazione?->costo_tessera,
            'azioniEsterne' => app(AzioniEsterne::class)->disponibili('scheda'),
        ]);
    }

    /**
     * Tab "Quote e Tessere": le quote del socio con i filtri e le azioni
     * della pagina delle quote (#178).
     *
     * @return array<string, mixed>
     */
    private function datiQuote(Request $request, Socio $socio): array
    {
        $tutte = $socio->quote;
        $aperte = $tutte->reject(fn (Quota $q) => $q->isPagata());
        $filtro = FiltroQuote::daRichiesta($request);
        $gateway = PaymentGatewaySetting::forTenant($socio->associazione_id);

        return [
            'filtroQuote' => $filtro,
            'quoteAnnullate' => $socio->quote()->conStato(Quota::STATO_ANNULLATA)->count(),
            'quoteFiltrate' => $filtro->applica(Quota::query()->where('socio_id', $socio->id))
                ->orderByDesc('data_scadenza')->get()
                // Già caricato: le azioni di ogni riga leggono nome e tutore
                ->each(fn (Quota $q) => $q->setRelation('socio', $socio)),
            // Con le quote del nucleo: allo sportello spesso paga uno per tutti
            'quoteInsieme' => PagamentiCumulativi::daIncassare($socio)->with('socio')->orderBy('data_scadenza')->orderBy('id')->limit(PagamentiCumulativi::MASSIMO)->get(),
            'riepilogoQuote' => [
                'versato' => (float) $tutte->filter(fn (Quota $q) => $q->isPagata())->sum(fn (Quota $q) => (float) $q->importo),
                'da_pagare' => (float) $aperte->sum(fn (Quota $q) => (float) $q->importo),
                'scaduto' => (float) $aperte->filter(fn (Quota $q) => $q->statoCalcolato() === Quota::STATO_SCADUTA)->sum(fn (Quota $q) => (float) $q->importo),
            ],
            'annoSociale' => AnnoSociale::per($socio->associazione),
            'asdAttiva' => (bool) $socio->associazione?->asd()->attiva,
            'corsiAttivi' => $socio->associazione?->corsi() !== null,
            'hasStripe' => $gateway !== null && $gateway->isStripeOperational(),
            'hasPayPal' => $gateway !== null && $gateway->isPayPalOperational(),
            'hasOnlineGateway' => $gateway !== null && $gateway->hasOperationalGateway(),
        ];
    }

    public function edit(Socio $socio): View
    {
        $this->authorize('update', $socio);

        $socio->load(['tags', 'valoriCampiPersonalizzati']);

        return view('soci.edit', $this->datiForm($socio) + [
            'socio' => $socio,
            'valoriCampi' => $socio->valoriCampiPersonalizzati->pluck('valore', 'campo_id'),
            'tagSelezionati' => $socio->tags->pluck('id')->all(),
        ]);
    }

    public function update(UpdateSocioRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('update', $socio);

        $this->socioService->aggiorna(
            $socio,
            $request->datiSocio(),
            $request->tagIds(),
            $request->campiPersonalizzati()
        );

        return redirect()
            ->route('soci.show', $socio)
            ->with('success', 'Socio aggiornato con successo.');
    }

    /**
     * Eliminazione nel cestino (soft delete — miglioramento 11).
     */
    public function destroy(Socio $socio): RedirectResponse
    {
        $this->authorize('delete', $socio);

        $socio->delete();

        return redirect()
            ->route('soci.index')
            ->with('success', 'Socio spostato nel cestino. Puoi ripristinarlo dal cestino.');
    }

    /**
     * Cestino soci (miglioramento 11).
     */
    public function cestino(): View
    {
        // Nomi ed email di chi è stato eliminato: solo a chi può ripristinarli
        $this->authorize('delete', new Socio);

        return view('soci.cestino', [
            'soci' => Socio::onlyTrashed()
                ->orderByDesc('deleted_at')
                ->paginate(25),
        ]);
    }

    public function restore(string $id): RedirectResponse
    {
        $socio = Socio::onlyTrashed()->findOrFail($id);

        $this->authorize('restore', $socio);

        $socio->restore();

        return redirect()
            ->route('soci.cestino')
            ->with('success', "Socio {$socio->nome_completo} ripristinato.");
    }

    public function forceDestroy(string $id): RedirectResponse
    {
        $socio = Socio::onlyTrashed()->findOrFail($id);

        $this->authorize('forceDelete', $socio);

        $socio->forceDelete();

        return redirect()
            ->route('soci.cestino')
            ->with('success', 'Socio eliminato definitivamente.');
    }

    /**
     * Export Excel/CSV con gli stessi filtri della lista (spec §1.11 + miglioramento 13).
     */
    public function export(Request $request, EsportaConModello $esporta)
    {
        $this->authorize('viewAny', Socio::class);

        $associazione = Associazione::find(Socio::currentAssociazioneId());
        $filter = new SociFilter($request->query(), $associazione);

        if (($modello = $esporta->scelto($request)) !== null) {
            return $esporta->scarica(
                $modello,
                SociExport::conTesseramenti($filter->build(), $filter)->orderBy((new Socio)->qualifyColumn('id')),
                fn (Socio $socio): Socio => $socio,
                filtri: $filter->usati(),
            );
        }

        $csv = $request->query('format', 'xlsx') === 'csv';
        Annota::esportazione(Socio::class, 'Elenco dei soci ('.($csv ? 'CSV' : 'Excel').')', $filter->build(), $filter->usati());
        $nomeFile = 'soci_'.OraItaliana::adesso()->format('Ymd_His');

        if ($csv) {
            return $this->exportCsv($filter, $nomeFile.'.csv');
        }

        return Excel::download(new SociExport($filter), $nomeFile.'.xlsx', ExcelFormat::XLSX);
    }

    /**
     * CSV in streaming (#57): righe scritte man mano, a blocchi di
     * EXPORT_BLOCCO soci con le relazioni precaricate, senza tenere in
     * memoria né l'elenco né il foglio. Separatore ';' e BOM come gli altri
     * CSV dell'app; CellaSicura contro le formule.
     */
    private function exportCsv(SociFilter $filter, string $nomeFile): StreamedResponse
    {
        // Scope di tenant e perimetro fissati ora, non quando parte lo stream;
        // l'ordine del filtro si chiude con l'id, quindi i blocchi sono stabili
        $query = SociExport::conTesseramenti($filter->build(), $filter)
            ->applyScopes();
        // Colonne ASD (qualifica e tesseramenti sportivi) solo con la modalità accesa
        $annoSociale = SociExport::annoSocialeAsd($filter);

        return response()->streamDownload(function () use ($query, $annoSociale): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(SociExport::intestazioni($annoSociale !== null)), ';');

            foreach ($query->lazy(self::EXPORT_BLOCCO) as $socio) {
                fputcsv($out, CellaSicura::riga(SociExport::riga($socio, $annoSociale)), ';');
            }

            fclose($out);
        }, $nomeFile, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Controlli automatici della nuova iscrizione: email e codice fiscale già
     * presenti nell'associazione, validità del codice fiscale e dati che se ne
     * ricavano (data di nascita, sesso). Usata anche dal form di modifica,
     * che passa il socio in "escludi": lì basta poter modificare quel socio.
     */
    public function verificaDati(Request $request, CodiceFiscaleDecoder $decoder, LuoghiNascita $luoghi): JsonResponse
    {
        if ($request->filled('escludi')) {
            $this->authorize('update', Socio::query()->findOrFail((string) $request->query('escludi')));
        } else {
            $this->authorize('create', Socio::class);
        }

        $email = mb_strtolower(trim((string) $request->query('email', '')));
        $cf = mb_strtoupper(trim((string) $request->query('codice_fiscale', '')));

        $risposta = ['email' => null, 'codice_fiscale' => null];

        if ($email !== '') {
            $risposta['email'] = [
                'valida' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
                'duplicato' => Socio::query()->withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists(),
            ];
        }

        if ($cf !== '') {
            $dati = $decoder->decodifica($cf);
            $luogo = $dati['codice_catastale_nascita'] ?? '';
            $risposta['codice_fiscale'] = [
                'valido' => $dati !== null,
                'duplicato' => Socio::query()->withTrashed()->where('codice_fiscale', $cf)
                    ->when($request->filled('escludi'), fn ($q) => $q->whereKeyNot((string) $request->query('escludi')))
                    ->exists(),
                'data_nascita' => $dati['data_nascita'] ?? null,
                'sesso' => $dati['sesso'] ?? null,
                'luogo_nascita' => $dati['luogo_nascita'] ?? null,
                'provincia_nascita' => $dati['provincia_nascita'] ?? null,
                'codice_catastale_nascita' => $dati['codice_catastale_nascita'] ?? null,
                'estero' => $dati['estero'] ?? false,
                'soppresso' => $dati['soppresso'] ?? false,
                // Altri nomi e province di allora: scritti così non sono un errore
                'nomi_luogo' => $luoghi->nomi($luogo),
                'province_luogo' => $luoghi->province($luogo),
            ];
        }

        return response()->json($risposta);
    }

    /**
     * Autocomplete soci (spec soci §12): solo soci Attivi del tenant,
     * match su nome/cognome in entrambi gli ordini, limite 20.
     */
    public function search(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Socio::class);

        $q = trim((string) $request->query('q', ''));

        if ($q === '') {
            return response()->json([]);
        }

        $query = Socio::query()->where('stato', Socio::STATO_ATTIVO);

        // Ogni token deve corrispondere a nome o cognome: copre sia
        // "Rossi Mario" sia "Mario Rossi" (equivalente delle CONCAT legacy).
        foreach (preg_split('/\s+/', $q) ?: [] as $token) {
            $query->where(function ($w) use ($token) {
                $w->where('nome', 'like', "%{$token}%")
                    ->orWhere('cognome', 'like', "%{$token}%");
            });
        }

        $risultati = $query->orderBy('cognome')->orderBy('nome')
            ->limit(20)
            ->get(['id', 'nome', 'cognome'])
            ->map(fn (Socio $s) => [
                'id' => $s->id,
                'nome_completo' => trim($s->cognome.' '.$s->nome),
            ]);

        return response()->json($risultati);
    }

    /**
     * Lookup condivisi dei form di creazione/modifica.
     *
     * @return array<string, mixed>
     */
    private function datiForm(?Socio $socio = null): array
    {
        $associazione = Associazione::find(Socio::currentAssociazioneId());

        return [
            'associazione' => $associazione,
            'sedi' => Sede::query()->orderBy('nome')->get(['id', 'nome']),
            'tipiSocio' => TipoSocio::query()->orderBy('nome')->get(['id', 'nome', 'costo_tessera']),
            'categorie' => CategoriaSocio::query()->orderBy('nome')->get(['id', 'nome']),
            'tags' => Tag::query()->orderBy('nome_tag')->get(),
            'campiPersonalizzati' => CampoPersonalizzato::query()->orderBy('ordine')->orderBy('nome_campo')->get(),
            'campiObbligatori' => app(RequiredFieldsConfig::class)
                ->per($associazione, RequiredFieldsConfig::CONTESTO_BACKEND),
            'stati' => Socio::statiPer($socio),
        ];
    }
}
