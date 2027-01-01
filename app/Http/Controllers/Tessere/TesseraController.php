<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tessere\GeneraMassivoTessereRequest;
use App\Http\Requests\Tessere\PdfTesseraRequest;
use App\Http\Requests\Tessere\StoreTesseraRequest;
use App\Http\Requests\Tessere\UpdateTesseraRequest;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\RegistroAttivita\Annota;
use App\Services\Soci\EsportaConModello;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\InvioTessere;
use App\Services\Tessere\TesseraGiaPresenteException;
use App\Services\Tessere\TesseraIssuer;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Services\Tessere\TesseraQrService;
use App\Services\Tessere\VincoloTessereAnnoService;
use App\Settings\TesseramentoSettings;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class TesseraController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly TesseraIssuer $issuer,
        private readonly TesseraQrService $qr,
        private readonly TesseraPdfRenderer $pdf,
        private readonly InvioTessere $invio,
    ) {}

    /**
     * Lista tessere con filtri (anno, ricerca, stato), grafici aggregati
     * e modalità AJAX (?ajax=1 → JSON {count, html}). Spec §4.6–4.8.
     */
    /**
     * Export CSV delle tessere con gli stessi filtri dell'elenco (anno, ricerca, stato).
     */
    public function export(Request $request, EsportaConModello $esporta): Response
    {
        $this->authorize('viewAny', Tessera::class);

        $anno = (int) $request->input('anno', AnnoSociale::delTenant()->corrente());
        $query = $this->queryFiltrata($anno, trim((string) $request->input('search', '')), (string) $request->input('stato', 'all'))
            ->with(['socio.tipoSocio'])
            ->select('tessere.*')
            ->orderBy('soci.cognome');

        $filtri = ['ricerca' => trim((string) $request->input('search', '')), 'stato' => $request->input('stato', 'all') !== 'all'];

        if (($modello = $esporta->scelto($request)) !== null) {
            $this->authorize('viewAny', Socio::class);

            return $esporta->scarica(
                $modello,
                // Solo la stagione delle tessere scelte: l'ente non riceve numeri vecchi
                $query->with(['socio.tesseramentiSportivi' => fn ($q) => $q->where('stagione', $anno)->orderBy('ente_nome')->orderBy('id')])->orderBy('soci.nome')->orderBy('tessere.id'),
                fn (Tessera $tessera): ?Socio => $tessera->socio?->setRelation('ultimaTessera', $tessera),
                'socio.',
                $filtri,
            );
        }

        Annota::esportazione(Tessera::class, "Elenco delle tessere {$anno}", $query, $filtri);

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(['Numero tessera', 'Numero socio', 'Cognome', 'Nome', 'Email', 'Tipo socio', 'Anno', 'Emessa il', 'Scade il', 'Stato', 'Template']), ';');
            foreach ($query->cursor() as $tessera) {
                fputcsv($out, CellaSicura::riga([
                    $tessera->numero_tessera,
                    $tessera->socio?->numero_socio,
                    $tessera->socio?->cognome,
                    $tessera->socio?->nome,
                    $tessera->socio?->email,
                    $tessera->socio?->tipoSocio?->nome,
                    $tessera->annoScritto(),
                    $tessera->data_emissione->format('d/m/Y'),
                    $tessera->data_scadenza->format('d/m/Y'),
                    $tessera->stato,
                    $tessera->template_tessera,
                ]), ';');
            }
            fclose($out);
        }, 'tessere-'.$anno.'-'.OraItaliana::adesso()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function index(Request $request): View|JsonResponse
    {
        $this->authorize('viewAny', Tessera::class);

        $associazione = $this->associazioneCorrente();

        // Anno sociale in corso: stagione sportiva per le ASD a stagione (issue #83)
        $annoSociale = AnnoSociale::per($associazione);
        $annoCorrente = $annoSociale->corrente();
        $anno = (int) $request->input('anno', $annoCorrente);
        $search = trim((string) $request->input('search', ''));
        $stato = (string) $request->input('stato', 'all');

        $query = $this->queryFiltrata($anno, $search, $stato);

        $tessere = (clone $query)
            ->with(['socio.tipoSocio', 'eventoCreazione'])
            ->select('tessere.*')
            ->withExists('emailInCoda')
            ->orderByDesc('tessere.anno_validita')
            ->orderBy('soci.cognome')
            ->get();

        $sogliaInScadenza = $associazione?->tesseramento()->giorni_notifica_scadenza ?? TesseramentoSettings::GIORNI_PREAVVISO_DEFAULT;

        if ($request->boolean('ajax')) {
            return response()->json([
                'count' => $tessere->count(),
                // Come nel titolo dell'elenco, che non è l'etichetta del menu degli anni
                'anno' => $annoSociale->scritto($anno),
                'html' => view('tessere.partials.risultati', [
                    'tessere' => $tessere,
                    'sogliaInScadenza' => $sogliaInScadenza,
                    'formatiStampa' => FormatoStampaTessera::opzioni(),
                ])->render(),
                'grafici' => view('tessere.partials.grafici', ['aggregati' => $this->aggregati($query), 'annoScritto' => $annoSociale->scritto($anno)])->render(),
            ]);
        }

        // Dropdown anni: DISTINCT anno_validita + anno corrente (spec §4.6)
        $anni = Tessera::query()
            ->distinct()
            ->pluck('anno_validita')
            ->map(fn ($a) => (int) $a)
            ->push($annoCorrente)
            ->unique()
            ->sortDesc()
            ->values();

        $sociAttivi = Socio::query()
            ->where('stato', Socio::STATO_ATTIVO)
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get(['id', 'nome', 'cognome', 'numero_socio']);

        $eventi = Evento::query()
            ->orderByDesc('data_evento')
            ->get(['id', 'titolo', 'data_evento']);

        return view('tessere.index', [
            'doppioniTessere' => $this->doppioniDaSistemare($associazione),
            'tessere' => $tessere,
            'anni' => $anni,
            'anno' => $anno,
            'search' => $search,
            'stato' => $stato,
            'aggregati' => $this->aggregati($query),
            'sociAttivi' => $sociAttivi,
            'eventi' => $eventi,
            'tipoScadenza' => $associazione ? $this->issuer->tipoScadenza($associazione) : Tessera::TIPO_SCADENZA_SOLARE,
            'sogliaInScadenza' => $sogliaInScadenza,
            'numeroSuggerito' => $annoCorrente.'0001',
            'formatiStampa' => FormatoStampaTessera::opzioni(),
            'annoCorrente' => $annoCorrente,
            'annoSociale' => $annoSociale,
            'scadenzaSuggerita' => $annoSociale->fine($annoCorrente)->toDateString(),
        ]);
    }

    /**
     * Tessere e ricavi teorici per tipo di socio (spec §4.8), con gli stessi
     * filtri dell'elenco.
     *
     * @param  Builder<Tessera>  $query
     * @return Collection<int, array{tipo: string, cnt: int, ricavi: float}>
     */
    private function aggregati(Builder $query): Collection
    {
        return (clone $query)
            ->leftJoin('tipi_socio', 'soci.tipo_socio_id', '=', 'tipi_socio.id')
            ->join('associazioni', 'associazioni.id', '=', 'tessere.associazione_id')
            ->selectRaw("COALESCE(tipi_socio.nome, tessere.template_tessera, 'Default') as tipo")
            ->selectRaw('COUNT(*) as cnt')
            ->selectRaw('SUM(COALESCE(tipi_socio.costo_tessera, associazioni.costo_tessera, 0)) as ricavi')
            ->groupBy('tipo')
            ->orderByDesc('cnt')
            ->toBase()
            ->get()
            ->map(fn ($r) => [
                'tipo' => (string) $r->tipo,
                'cnt' => (int) $r->cnt,
                'ricavi' => round((float) $r->ricavi, 2),
            ]);
    }

    /**
     * Creazione tessera singola (con email "rinnovo_tessera" best-effort).
     */
    public function store(StoreTesseraRequest $request): RedirectResponse
    {
        $dati = $request->validated();

        /** @var Socio $socio */
        $socio = Socio::query()->findOrFail($dati['socio_id']);

        try {
            $this->issuer->emetti($socio, [
                'anno_validita' => (int) $dati['anno_validita'],
                'numero_tessera' => $dati['numero_tessera'],
                'data_emissione' => $dati['data_emissione'],
                'data_scadenza' => $dati['data_scadenza'] ?? null,
                'stato' => $dati['stato'],
                'evento_creazione_id' => $dati['evento_creazione_id'] ?? null,
            ], accodaEmail: true);
        } catch (TesseraGiaPresenteException $e) {
            // Tessera dell'anno emessa da un flusso concorrente dopo la
            // validazione (pagamento online, generazione massiva)
            throw ValidationException::withMessages(['anno_validita' => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            // Numero tessera preso da un'altra emissione dopo la validazione
            throw ValidationException::withMessages(['numero_tessera' => 'Numero tessera già esistente per questa associazione.']);
        }

        return redirect()
            ->route('tessere.index', ['anno' => $dati['anno_validita']])
            ->with('success', 'Tessera creata con successo.');
    }

    /**
     * Modifica tessera. tipo_scadenza resta forzato al default associazione;
     * nessuna email all'update (spec §4.2).
     */
    public function update(UpdateTesseraRequest $request, Tessera $tessera): RedirectResponse
    {
        $dati = $request->validated();

        $associazione = $this->associazioneCorrente();
        $tipoScadenza = $associazione
            ? $this->issuer->tipoScadenza($associazione)
            : $tessera->tipo_scadenza;

        $dataScadenza = $dati['data_scadenza'] ?? null;
        if (empty($dataScadenza)) {
            $dataScadenza = $this->issuer
                ->calcolaScadenza($tipoScadenza, (int) $dati['anno_validita'], Carbon::parse($dati['data_emissione']), $associazione)
                ->toDateString();
        }

        // Il socio passa dalla query Eloquent (scope tenant e sede), come in store()
        $socio = Socio::query()->findOrFail($dati['socio_id']);

        try {
            $tessera->update([
                'socio_id' => $socio->id,
                'numero_tessera' => $dati['numero_tessera'],
                'anno_validita' => (int) $dati['anno_validita'],
                'data_emissione' => $dati['data_emissione'],
                'data_scadenza' => $dataScadenza,
                'stato' => $dati['stato'],
                'tipo_scadenza' => $tipoScadenza,
                'evento_creazione_id' => $dati['evento_creazione_id'] ?? null,
                // Il nuovo intestatario non ha ancora ricevuto niente
                'inviata_il' => $tessera->socio_id === $socio->id ? $tessera->inviata_il : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Vincoli unique occupati da un'emissione concorrente dopo la
            // validazione: tessera non annullata del socio per l'anno o
            // numero tessera. Senza global scope (tenant esplicito): la
            // tessera in conflitto può essere fuori dal perimetro di sede
            // dell'operatore e va comunque riconosciuta come doppione
            $doppione = $dati['stato'] !== Tessera::STATO_ANNULLATA && Tessera::query()
                ->withoutGlobalScopes()
                ->where('associazione_id', $tessera->associazione_id)
                ->whereKeyNot($tessera->id)
                ->where('socio_id', $dati['socio_id'])
                ->where('anno_validita', (int) $dati['anno_validita'])
                ->where('stato', '<>', Tessera::STATO_ANNULLATA)
                ->exists();

            throw ValidationException::withMessages($doppione
                ? ['anno_validita' => (new TesseraGiaPresenteException((int) $dati['anno_validita'], AnnoSociale::delTenant()))->getMessage()]
                : ['numero_tessera' => 'Numero tessera già esistente per questa associazione.']);
        }

        return redirect()
            ->route('tessere.index', ['anno' => $dati['anno_validita']])
            ->with('success', 'Tessera aggiornata con successo.');
    }

    /**
     * Eliminazione (hard delete come il legacy; audit via activity log).
     */
    public function destroy(Tessera $tessera): RedirectResponse
    {
        $this->authorize('delete', $tessera);

        $tessera->delete();

        return redirect()
            ->route('tessere.index')
            ->with('success', 'Tessera eliminata.');
    }

    /**
     * Generazione massiva "Genera Tessere {anno}" (spec §4.3).
     */
    public function generaMassivo(GeneraMassivoTessereRequest $request): RedirectResponse
    {
        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('tessere.index')->with('error', 'Nessuna associazione selezionata.');
        }

        $anno = (int) $request->validated('anno_validita');
        $emesse = [];

        try {
            $generate = $this->issuer->generaMassivo($associazione, $anno, $request->validated('evento_creazione_id'), function (Tessera $tessera) use (&$emesse): void {
                $emesse[] = $tessera->id;
            });
        } catch (\Throwable $e) {
            report($e);

            // Una transazione per socio: le tessere emesse prima dell'errore
            // restano, rilanciando si completano solo le mancanti
            return redirect()
                ->route('tessere.index', ['anno' => $anno])
                ->with('error', 'Errore durante la generazione massiva: alcune tessere potrebbero essere già state generate. Riprova più tardi per completare le mancanti.');
        }

        return redirect()
            ->route('tessere.index', ['anno' => $anno])
            ->with('success', "Generate {$generate} nuove tessere per l'anno ".AnnoSociale::per($associazione)->scritto($anno).'.')
            ->with('tessere_emesse', $emesse === [] ? null : ['lotto' => $this->invio->ricordaEmesse($associazione, $emesse), 'da' => 0, 'quante' => $generate]);
    }

    /**
     * Emissione/rinnovo on-demand per socio (fix bug legacy §6.6: l'emissione
     * è un POST esplicito, il download PDF resta un GET idempotente).
     */
    public function emetti(Socio $socio): RedirectResponse
    {
        $this->authorize('create', Tessera::class);

        $tessera = $this->issuer->emettiSeAssente($socio);

        return redirect()->route('tessere.pdf', $tessera);
    }

    /**
     * Download PDF della tessera (GET idempotente, layout legacy §6.5).
     */
    public function pdf(PdfTesseraRequest $request, Tessera $tessera): Response
    {
        $this->authorize('view', $tessera);

        // Compat dati legacy: qr_code_url persistito se mancante
        if (empty($tessera->qr_code_url)) {
            $tessera->qr_code_url = $this->qr->verificationUrl($tessera);
            $tessera->save();
        }

        return $this->pdf->render($tessera, $request->formato());
    }

    /**
     * Stampa tessera formato card 350×210 px (HTML stampabile, spec §7).
     * Con un disegno in uso si apre il PDF CR80, che è la tessera vera.
     */
    public function stampa(Tessera $tessera): View|Response
    {
        $this->authorize('view', $tessera);

        $tessera->load('socio');
        $associazione = $tessera->associazione;

        if ($associazione !== null && $tessera->socio !== null && $this->pdf->haDisegno($tessera->socio, $associazione)) {
            return $this->pdf->render($tessera, FormatoStampaTessera::CR80);
        }

        $qrDataUri = $this->qr->generateDataUri(
            $this->qr->urlPerStampa($tessera),
            3
        );

        return view('tessere.stampa-card', [
            'tessera' => $tessera,
            'socio' => $tessera->socio,
            'associazione' => $associazione,
            'qrDataUri' => $qrDataUri,
        ]);
    }

    /**
     * Query base filtrata (lista + grafici condividono le stesse condizioni).
     *
     * @return Builder<Tessera>
     */
    private function queryFiltrata(int $anno, string $search, string $stato): Builder
    {
        $query = Tessera::query()
            ->join('soci', 'tessere.socio_id', '=', 'soci.id')
            ->whereNull('soci.deleted_at')
            ->where('tessere.anno_validita', $anno);

        if ($search !== '') {
            foreach (preg_split('/\s+/', $search) ?: [] as $parola) {
                $like = '%'.addcslashes($parola, '%_\\').'%';
                $query->where(function (Builder $q) use ($like) {
                    $q->where('soci.nome', 'like', $like)
                        ->orWhere('soci.cognome', 'like', $like)
                        ->orWhere('soci.numero_socio', 'like', $like)
                        ->orWhere('tessere.numero_tessera', 'like', $like);
                });
            }
        }

        // Filtri stato con semantica coerente (fix incoerenza legacy §9.2):
        // 'Attiva' = valida di fatto, 'Scaduta' = scaduta di fatto o marcata tale.
        match ($stato) {
            Tessera::STATO_ATTIVA => $query->valide(),
            Tessera::STATO_SCADUTA => $query->scaduteEffettive(),
            Tessera::STATO_SOSPESA, Tessera::STATO_ANNULLATA => $query->where('tessere.stato', $stato),
            default => $query,
        };

        return $query;
    }

    /**
     * Tessere doppie (stesso socio e anno, non annullate) rimaste fuori dal
     * vincolo socio/anno (da prima del vincolo o dall'import legacy): elenca
     * quelle dei soci visibili all'utente (associazione e perimetro sedi), il
     * numero di quelle dei soci nel cestino (da ripristinare per correggerle)
     * e quello delle altre fuori vista (altre sedi), che lo bloccano comunque.
     *
     * Sola lettura, limitata ai soci dell'associazione corrente: applicare il
     * vincolo (DDL) e riallineare la colonna (update su tutta la tabella,
     * cross-tenant) spetta al comando notturno tessere:applica-vincolo-anno e
     * al salvataggio della singola tessera, non a ogni apertura della pagina.
     *
     * @return array{visibili: Collection<int, \stdClass>, cestino: int, altri: int}|null
     */
    private function doppioniDaSistemare(?Associazione $associazione): ?array
    {
        // Anche con il vincolo attivo possono esserci doppioni rimasti fuori
        // (import legacy): l'elenco si basa sulle tessere, non sull'indice
        $tutti = app(VincoloTessereAnnoService::class)->doppioni($associazione?->id);
        if ($tutti->isEmpty()) {
            return null;
        }

        $idSoci = $tutti->pluck('socio_id')->unique()->values();
        $sociVisibili = Socio::query()
            ->whereIn('id', $idSoci)
            ->when($associazione !== null, fn ($q) => $q->where('associazione_id', $associazione->id))
            ->pluck('id')
            ->flip();
        $sociNelCestino = Socio::onlyTrashed()
            ->whereIn('id', $idSoci)
            ->when($associazione !== null, fn ($q) => $q->where('associazione_id', $associazione->id))
            ->pluck('id')
            ->flip();
        $visibili = $tutti->filter(fn (\stdClass $riga): bool => $sociVisibili->has($riga->socio_id))->values();
        $cestino = $tutti->filter(fn (\stdClass $riga): bool => $sociNelCestino->has($riga->socio_id))->count();

        // Numeri tessera solo dell'associazione corrente: una riga legacy di
        // un'altra associazione (stesso socio e anno) conta per il vincolo ma
        // qui compare solo come numero di tessere non mostrate
        if ($associazione !== null && $visibili->isNotEmpty()) {
            $numeri = Tessera::allTenants()
                ->where('associazione_id', $associazione->id)
                ->whereIn('socio_id', $visibili->pluck('socio_id')->unique()->values())
                ->where('stato', '<>', Tessera::STATO_ANNULLATA)
                ->orderBy('numero_tessera')
                ->get(['socio_id', 'anno_validita', 'numero_tessera'])
                ->groupBy(fn (Tessera $t): string => $t->socio_id.'|'.$t->anno_validita);
            foreach ($visibili as $riga) {
                $proprie = $numeri->get($riga->socio_id.'|'.$riga->anno, collect())->pluck('numero_tessera');
                $riga->numeri = $proprie->implode(', ');
                $riga->altre_associazioni = $riga->totale - $proprie->count();
            }
        }

        return [
            'visibili' => $visibili,
            'cestino' => $cestino,
            'altri' => $tutti->count() - $visibili->count() - $cestino,
        ];
    }

    private function associazioneCorrente(): ?Associazione
    {
        $id = session('associazione_id');

        return $id ? Associazione::query()->find($id) : null;
    }
}
