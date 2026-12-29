<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\CaricaLettureFileRequest;
use App\Http\Requests\Struttura\SalvaRiunioneRequest;
use App\Http\Requests\Struttura\SalvaVotazioneRiunioneRequest;
use App\Models\Carica;
use App\Models\DelegaRiunione;
use App\Models\Elezione;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VotazioneRiunione;
use App\Models\VotoRiunione;
use App\Notifications\Struttura\ConvocazioneRiunioneNotification;
use App\Services\Iscrizioni\AllegatoAmmissioni;
use App\Services\Iscrizioni\SedutaAmmissioni;
use App\Services\RegistroAttivita\Annota;
use App\Services\Struttura\AssembleaService;
use App\Services\Struttura\ConflittiService;
use App\Services\Struttura\DelegaNonValidaException;
use App\Services\Struttura\DelegheService;
use App\Services\Struttura\ElezioniService;
use App\Services\Struttura\ModelliDelibera;
use App\Services\Struttura\ProposteService;
use App\Services\Tessere\CodiceCheckin;
use App\Services\Tessere\RicercaSociCheckinService;
use App\Support\PerimetroSedi;
use App\Support\RiepilogoLettureFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;
use Throwable;

/**
 * Riunioni degli organi sociali (f.17-18 del piano "Organizzazione 3"):
 * - CRUD con ordine del giorno strutturato (odg json [{punto, descrizione, maggioranza}]);
 * - direttivo: inviti agli intestatari delle cariche attive (round 1) + utenti
 *   admin, con convocazione email brandizzata (ShouldQueue) e stato presenza;
 * - assemblea dei soci (issue #6): elenco aventi diritto, appello con lettura
 *   della tessera, quorum costitutivo ed esiti calcolati dalla maggioranza;
 *   deleghe registrate dalla segreteria (issue #7);
 * - votazioni per punto sulle riunioni svolte (f.18);
 * - "Genera bozza verbale" → crea un Verbale precompilato con numerazione
 *   automatica (modulo verbali esistente).
 *
 * Governance: policy RiunionePolicy, famiglia di permessi riunioni.*.
 */
class RiunioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly AssembleaService $assemblea,
        private readonly DelegheService $deleghe,
        private readonly SedutaAmmissioni $ammissioni,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Riunione::class);

        $search = trim((string) $request->query('search', ''));
        $stato = (string) $request->query('stato', 'all');
        $organo = (string) $request->query('organo', 'all');

        $riunioni = Riunione::query()
            ->with(['spazio', 'verbale'])
            ->withCount(['partecipanti', 'votazioni'])
            ->when($search !== '', fn ($q) => $q->where('titolo', 'like', "%{$search}%"))
            ->when(
                $stato !== '' && $stato !== 'all' && in_array($stato, Riunione::STATI, true),
                fn ($q) => $q->where('stato', $stato)
            )
            ->when(
                array_key_exists($organo, Riunione::ORGANI),
                fn ($q) => $q->where('organo', $organo)
            )
            ->orderByDesc('data_ora')
            ->paginate(20)
            ->withQueryString();

        $spazi = Spazio::query()->where('attivo', true)->orderBy('nome')->get(['id', 'nome']);

        return view('struttura.riunioni.index', [
            'riunioni' => $riunioni,
            'search' => $search,
            'stato' => $stato,
            'organo' => $organo,
            'stati' => Riunione::STATI,
            'spazi' => $spazi,
        ]);
    }

    public function show(Riunione $riunione): View
    {
        $this->authorize('view', $riunione);

        $riunione->load([
            'spazio',
            'verbale',
            'votazioni' => fn ($q) => $q->orderBy('punto_indice')->withCount('votanti'),
            'conflitti.socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
        ]);

        // In assemblea l'elenco può contare centinaia di soci: si consulta
        // nella pagina dell'appello, qui bastano i numeri del quorum
        if ($riunione->isAssemblea()) {
            $riunione->load([
                'deleghe' => fn ($q) => $q->orderBy('created_at'),
                'elezioni' => fn ($q) => $q->withCount(['candidature' => fn ($c) => $c->valide()])->orderBy('created_at'),
                'deleghe.delegante' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
                'deleghe.delegato' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
            ]);
        } else {
            $riunione->load([
                'partecipanti' => fn ($q) => $q->orderBy('carica_ruolo'),
                'partecipanti.socio' => fn ($q) => $q->withTrashed(),
                'partecipanti.utente',
            ]);
        }

        // Candidati soci: i voti di quel punto si registrano nella pagina delle ammissioni
        $vedeAmmissioni = ! $riunione->isAssemblea() && ! PerimetroSedi::limitato() && auth()->user()?->can('viewAny', RichiestaIscrizione::class);
        $riunione->load(['sedutaAmmissione' => fn ($q) => $q->withCount('candidati')]);

        // Votazioni indicizzate per punto OdG (per il form per-punto, f.18)
        $votazioniPerPunto = $riunione->votazioni->keyBy('punto_indice');

        $spazi = Spazio::query()->where('attivo', true)->orderBy('nome')->get(['id', 'nome']);

        return view('struttura.riunioni.show', [
            'riunione' => $riunione,
            'votazioniPerPunto' => $votazioniPerPunto,
            // Il testo si vede solo a chi scrive il verbale
            'testiDelibera' => auth()->user()?->can('update', $riunione)
                ? array_map(fn (int $i): ?string => app(ModelliDelibera::class)->perPunto($riunione, $i), array_keys(array_values($riunione->odg ?? [])))
                : [],
            'quorum' => $riunione->isAssemblea() ? $this->assemblea->quorum($riunione) : null,
            'vedeAmmissioni' => $vedeAmmissioni,
            'puntoAmmissioni' => ($riunione->sedutaAmmissione->candidati_count ?? 0) === 0 ? null : $riunione->sedutaAmmissione->punto_indice,
            'stati' => Riunione::STATI,
            'esiti' => VotazioneRiunione::ESITI,
            'spazi' => $spazi,
        ]);
    }

    /**
     * Calcola o aggiorna l'elenco degli aventi diritto di un'assemblea (issue #6).
     */
    public function aventiDiritto(Riunione $riunione): RedirectResponse
    {
        $this->authorize('update', $riunione);

        if (! $riunione->isAssemblea()) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'L\'elenco degli aventi diritto si calcola solo per le assemblee dei soci.');
        }

        if ($riunione->stato !== Riunione::STATO_PIANIFICATA) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'L\'elenco degli aventi diritto si aggiorna solo prima dello svolgimento dell\'assemblea.');
        }

        $esito = $this->assemblea->generaAventiDiritto($riunione);

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', sprintf(
                'Elenco aventi diritto aggiornato: %d soci in elenco (%d aggiunti, %d rimossi).',
                $esito['totale'],
                $esito['aggiunti'],
                $esito['rimossi'],
            ));
    }

    /**
     * Appello dell'assemblea (issue #6): elenco ricercabile degli aventi
     * diritto con presenza a un clic, lettura della tessera e quorum.
     */
    public function appello(Request $request, Riunione $riunione): View|RedirectResponse
    {
        $this->authorize('appello', $riunione);

        if (! $riunione->isAssemblea()) {
            return redirect()->route('riunioni.show', $riunione);
        }

        $search = trim((string) $request->query('search', ''));
        $filtro = (string) $request->query('filtro', 'tutti');

        $partecipanti = RiunionePartecipante::query()
            ->where('riunioni_partecipanti.riunione_id', $riunione->id)
            ->join('soci', 'soci.id', '=', 'riunioni_partecipanti.socio_id')
            ->select('riunioni_partecipanti.*')
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('soci.cognome', 'like', "%{$search}%")
                        ->orWhere('soci.nome', 'like', "%{$search}%")
                        ->orWhere('soci.numero_socio', $search);
                });
            })
            ->when($filtro === 'presenti', fn ($q) => $q->where('riunioni_partecipanti.stato', RiunionePartecipante::STATO_CONFERMATO))
            ->when($filtro === 'non_presenti', fn ($q) => $q->where('riunioni_partecipanti.stato', '!=', RiunionePartecipante::STATO_CONFERMATO))
            ->orderBy('soci.cognome')
            ->orderBy('soci.nome')
            ->paginate(50)
            ->withQueryString();

        $sociPagina = $partecipanti->getCollection()->pluck('socio_id');
        $deleghe = DelegaRiunione::query()
            ->where('riunione_id', $riunione->id)
            ->where(fn ($q) => $q->whereIn('delegato_socio_id', $sociPagina)->orWhereIn('delegante_socio_id', $sociPagina))
            ->with([
                'delegante' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
                'delegato' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
            ])
            ->get();

        return view('struttura.riunioni.appello', [
            'riunione' => $riunione,
            'partecipanti' => $partecipanti,
            'delegheRicevute' => $deleghe->groupBy('delegato_socio_id'),
            'delegheDate' => $deleghe->keyBy('delegante_socio_id'),
            'quorum' => $this->assemblea->quorum($riunione),
            'search' => $search,
            'filtro' => $filtro,
        ]);
    }

    /**
     * Registra la presenza in assemblea dal codice letto (QR della tessera,
     * numero tessera o numero socio): pensato per i lettori che "scrivono"
     * il codice nel campo e premono invio. In alternativa al codice accetta
     * socio_id, il socio scelto dalla ricerca per nome (issue #50).
     */
    public function registraPresenzaCodice(Request $request, Riunione $riunione): RedirectResponse|JsonResponse
    {
        $this->authorize('registraPresenze', $riunione);

        abort_unless($riunione->isAssemblea(), 404);

        // Con un client fetch (lettori USB, issue #51) la risposta è JSON e la
        // pagina non si ricarica: le letture che arrivano intanto non si perdono.
        // Il redirect con il messaggio flash resta per il form classico.
        $json = $request->expectsJson();

        $validatore = validator($request->all(), [
            'codice' => ['nullable', 'string', 'max:255', 'required_without:socio_id'],
            'socio_id' => ['nullable', 'uuid'],
        ]);
        if ($validatore->fails()) {
            if (! $json) {
                $validatore->validate();
            }

            return $this->esitoAppello($riunione, 'err', $validatore->errors()->first(), null, 422);
        }
        $dati = $validatore->validated();
        $codice = trim((string) ($dati['codice'] ?? ''));
        $socioId = $dati['socio_id'] ?? null;

        if (($motivo = $this->assemblea->motivoPresenzeBloccate($riunione)) !== null) {
            return $json
                ? $this->esitoAppello($riunione, 'err', $motivo, null, 409)
                : redirect()->route('riunioni.appello', $riunione)->with('error', $motivo);
        }

        // Il socio scelto per nome deve essere nel perimetro di sede dell'operatore
        $partecipante = $socioId !== null
            ? (Socio::query()->whereKey($socioId)->exists() ? $this->assemblea->partecipantePerSocio($riunione, $socioId) : null)
            : $this->assemblea->partecipanteDaCodice($riunione, $codice);

        if ($partecipante === null) {
            $messaggio = $socioId !== null
                ? 'Il socio scelto non è tra gli aventi diritto di questa assemblea.'
                : "Nessun avente diritto corrisponde al codice \"{$codice}\".";

            return $json
                ? $this->esitoAppello($riunione, 'err', $messaggio, null, 404)
                : redirect()->route('riunioni.appello', $riunione)->with('error', $messaggio);
        }

        $nome = $partecipante->nomeCompleto();

        if ($partecipante->isPresente()) {
            return $json
                ? $this->esitoAppello($riunione, 'dup', "{$nome} risulta già presente.", $partecipante)
                : redirect()->route('riunioni.appello', $riunione)->with('warning', "{$nome} risulta già presente.");
        }

        $partecipante->update([
            'stato' => RiunionePartecipante::STATO_CONFERMATO,
            'presente_at' => now(),
        ]);

        return $json
            ? $this->esitoAppello($riunione, 'ok', "Presenza registrata: {$nome}.", $partecipante)
            : redirect()->route('riunioni.appello', $riunione)->with('success', "Presenza registrata: {$nome}.");
    }

    /**
     * Esito JSON dell'appello: esito ok/dup/err, nome, messaggio, socio e il
     * riquadro del quorum già aggiornato (partial _quorum).
     */
    private function esitoAppello(Riunione $riunione, string $esito, string $messaggio, ?RiunionePartecipante $partecipante, int $status = 200): JsonResponse
    {
        return response()->json([
            'esito' => $esito,
            'nome' => $partecipante?->nomeCompleto(),
            'socio_id' => $partecipante?->socio_id,
            'presente_dalle' => $partecipante?->oraPresenza(),
            'messaggio' => $messaggio,
            'quorum' => view('struttura.riunioni._quorum', [
                'riunione' => $riunione,
                'quorum' => $this->assemblea->quorum($riunione),
            ])->render(),
        ], $status);
    }

    /**
     * Ricerca per nome tra gli aventi diritto dell'assemblea (issue #50):
     * chi non è avente diritto non viene proposto. Chi fa solo il check-in
     * (#74) trova solo i soci attivi, senza stato né contatto, come al kiosk
     * e al check-in degli eventi.
     */
    public function cercaAppello(Request $request, Riunione $riunione, RicercaSociCheckinService $ricerca): JsonResponse
    {
        $this->authorize('registraPresenze', $riunione);

        abort_unless($riunione->isAssemblea(), 404);

        $aventiDiritto = RiunionePartecipante::query()
            ->where('riunione_id', $riunione->id)
            ->whereNotNull('socio_id')
            ->select('socio_id');
        $vedeSoci = $request->user()?->can('viewAny', Socio::class) ?? false;

        return response()->json([
            'risultati' => $ricerca->cerca(
                (string) $request->query('q', ''),
                function (Builder $query) use ($aventiDiritto, $vedeSoci): void {
                    $query->whereIn('id', $aventiDiritto)
                        ->when(! $vedeSoci, fn (Builder $q) => $q->where('stato', Socio::STATO_ATTIVO));
                },
                $vedeSoci,
            ),
        ]);
    }

    /**
     * Appello da un file del lettore (.txt/.csv, issue #66): un codice per
     * riga, registrato come dal campo del lettore. Un codice ripetuto nel
     * file conta una volta sola.
     */
    public function registraPresenzeFile(CaricaLettureFileRequest $request, Riunione $riunione): RedirectResponse
    {
        $this->authorize('registraPresenze', $riunione);

        abort_unless($riunione->isAssemblea(), 404);

        if (($motivo = $this->assemblea->motivoPresenzeBloccate($riunione)) !== null) {
            return redirect()->route('riunioni.appello', $riunione)->with('error', $motivo);
        }

        $riepilogo = new RiepilogoLettureFile;

        foreach ($request->codici() as $riga => $codice) {
            // Stessa normalizzazione del check-in: UUID del QR in minuscolo
            if ($riepilogo->ripetuto(CodiceCheckin::chiave($codice))) {
                continue;
            }

            $riepilogo->aggiungi($riga, $codice, $this->assemblea->registraPresenza($riunione, $codice));
        }

        return redirect()
            ->route('riunioni.appello', $riunione)
            ->with('esito_file', $riepilogo->perSessione('Appello da file'));
    }

    public function store(SalvaRiunioneRequest $request): RedirectResponse
    {
        $riunione = Riunione::create($request->validated());

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', 'Riunione creata con successo!');
    }

    public function update(SalvaRiunioneRequest $request, Riunione $riunione): RedirectResponse
    {
        DB::transaction(function () use ($request, $riunione): void {
            $prima = $riunione->odg ?? [];
            $riunione->update($request->validated());
            // Anche la seduta di ammissione segue il suo punto
            $seduta = $riunione->sedutaAmmissione()->lockForUpdate()->first();
            $seduta?->update(['punto_indice' => $this->ammissioni->nuovoIndice($seduta, $prima, $riunione->odg ?? [])]);
        });

        // L'OdG può essere stato riordinato: le proposte seguono il proprio punto
        app(ProposteService::class)->riallineaOdg($riunione);

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', 'Riunione aggiornata con successo!');
    }

    public function destroy(Riunione $riunione): RedirectResponse
    {
        $this->authorize('delete', $riunione);

        // Una riunione con risultati definitivi (eletti proclamati, votazioni
        // concluse) è documentazione dell'ente: non si elimina
        $proclamate = $riunione->elezioni()->where('stato', Elezione::STATO_PROCLAMATA)->exists();

        if ($riunione->sedutaAmmissione?->registrata()) {
            return redirect()->route('riunioni.show', $riunione)->with('error', 'In questa riunione sono stati ammessi dei soci: non si può eliminare.');
        }

        if ($proclamate || $this->assemblea->haVotazioniChiuse($riunione)) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('error', $proclamate
                    ? 'La riunione ha elezioni con eletti già proclamati: non si può eliminare. Se non si è tenuta, impostala come annullata.'
                    : 'La riunione ha votazioni già concluse: non si può eliminare. Se non si è tenuta, impostala come annullata.');
        }

        $riunione->delete();

        return redirect()->route('riunioni.index')->with('success', 'Riunione eliminata con successo!');
    }

    /**
     * Invita gli intestatari delle cariche attive (round 1) e gli utenti
     * admin del tenant come partecipanti, poi invia la convocazione email
     * brandizzata (f.17). Idempotente: gli inviti già presenti non vengono
     * duplicati (unique riunione+socio / riunione+utente).
     */
    public function convoca(Riunione $riunione): RedirectResponse
    {
        $this->authorize('update', $riunione);

        if ($riunione->stato === Riunione::STATO_ANNULLATA) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'La riunione è annullata: non è possibile inviare la convocazione.');
        }

        if ($riunione->isAssemblea()) {
            return $this->convocaAssemblea($riunione);
        }

        DB::transaction(function () use ($riunione) {
            // Intestatari delle cariche attive (round 1)
            $cariche = Carica::query()->attive()->get();

            foreach ($cariche as $carica) {
                RiunionePartecipante::firstOrCreate(
                    [
                        'riunione_id' => $riunione->id,
                        'socio_id' => $carica->socio_id,
                    ],
                    [
                        'associazione_id' => $riunione->associazione_id,
                        'carica_ruolo' => $carica->ruolo,
                        'stato' => RiunionePartecipante::STATO_INVITATO,
                    ]
                );
            }

            $riunione->forceFill(['convocazione_inviata_at' => now()])->save();
        });

        // Notifica i partecipanti soci (carica) + utenti admin del tenant.
        // withTrashed() serve solo a risolvere la relazione (i nomi storici);
        // i soci soft-deleted vanno comunque esclusi dai destinatari email.
        $riunione->load(['partecipanti.socio' => fn ($q) => $q->withTrashed()]);

        $sociDestinatari = $riunione->partecipanti
            ->pluck('socio')
            ->filter(fn ($socio) => $socio !== null && ! $socio->trashed() && filled($socio->email));

        $utentiAdmin = Utente::query()
            ->where('associazione_id', $riunione->associazione_id)
            ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
            ->where('attivo', true)
            ->get();

        if ($sociDestinatari->isNotEmpty()) {
            Notification::send($sociDestinatari, new ConvocazioneRiunioneNotification($riunione));
        }

        if ($utentiAdmin->isNotEmpty()) {
            Notification::send($utentiAdmin, new ConvocazioneRiunioneNotification($riunione));
        }
        Annota::invio($riunione, 'Convocazione: '.$riunione->titolo, $sociDestinatari->count() + $utentiAdmin->count());

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', 'Convocazione inviata ai membri dell\'organo direttivo.');
    }

    /** Un PDF tra gli allegati di un'assemblea: chi è convocato lo apre dall'area soci, oppure no. */
    public function mostraDocumento(Request $request, Riunione $riunione, int $media): RedirectResponse
    {
        $this->authorize('update', $riunione);
        $documento = $riunione->getMedia(Riunione::COLLEZIONE_ALLEGATI)->firstWhere('id', $media);
        abort_if($documento === null || $documento->mime_type !== 'application/pdf' || ! $riunione->isAssemblea(), 404);

        $visibile = $request->boolean('visibile');
        $documento->setCustomProperty(Riunione::PER_I_PARTECIPANTI, $visibile)->save();

        return back()->with('success', $visibile ? 'I convocati trovano il documento in area soci.' : 'Il documento non si vede più in area soci.');
    }

    /**
     * Delega registrata dalla segreteria (modulo cartaceo, issue #7):
     * delegante e delegato si indicano con numero socio, numero tessera
     * o QR della tessera. Il modulo firmato va tra gli allegati della riunione.
     */
    public function registraDelega(Request $request, Riunione $riunione): RedirectResponse
    {
        $this->authorize('update', $riunione);

        $dati = $request->validate([
            'delegante' => ['required', 'string', 'max:255'],
            'delegato' => ['required', 'string', 'max:255'],
        ]);

        $sociId = [];
        foreach (['delegante', 'delegato'] as $ruolo) {
            $sociId[$ruolo] = $this->assemblea->socioIdDaCodice($dati[$ruolo]);

            if ($sociId[$ruolo] === null) {
                return redirect()
                    ->route('riunioni.show', $riunione)
                    ->with('error', "Nessun socio corrisponde al codice del {$ruolo} \"{$dati[$ruolo]}\".");
            }
        }

        $soci = Socio::query()->withoutGlobalScope('sede')->whereKey(array_values($sociId))->get()->keyBy('id');

        // Codice di una tessera rimasta a un socio cancellato
        foreach ($sociId as $ruolo => $id) {
            if (! $soci->has($id)) {
                return redirect()
                    ->route('riunioni.show', $riunione)
                    ->with('error', "Il codice del {$ruolo} \"{$dati[$ruolo]}\" appartiene a un socio non più in anagrafica.");
            }
        }

        try {
            $delega = $this->deleghe->registra(
                $riunione,
                $soci[$sociId['delegante']],
                $soci[$sociId['delegato']],
                DelegaRiunione::ORIGINE_SEGRETERIA,
                $request->user(),
            );
        } catch (DelegaNonValidaException $e) {
            return redirect()->route('riunioni.show', $riunione)->with('error', $e->getMessage());
        }

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', "Delega registrata: {$delega->delegante->nome_completo} delega {$delega->delegato->nome_completo}.");
    }

    public function revocaDelega(Riunione $riunione, DelegaRiunione $delega): RedirectResponse
    {
        $this->authorize('update', $riunione);

        abort_unless($delega->riunione_id === $riunione->id, 404);

        try {
            $this->deleghe->revoca($delega, DelegaRiunione::ORIGINE_SEGRETERIA);
        } catch (DelegaNonValidaException $e) {
            return redirect()->route('riunioni.show', $riunione)->with('error', $e->getMessage());
        }

        return redirect()->route('riunioni.show', $riunione)->with('success', 'Delega revocata.');
    }

    /**
     * Convocazione dell'assemblea (issue #6): a tutti gli aventi diritto con
     * email e senza opt-out, come le convocazioni inviate dagli annunci.
     * L'elenco viene calcolato se non esiste ancora.
     */
    private function convocaAssemblea(Riunione $riunione): RedirectResponse
    {
        if ($riunione->aventi_diritto_at === null) {
            $this->assemblea->generaAventiDiritto($riunione);
        }

        $destinatari = Socio::query()
            ->withoutGlobalScope('sede')
            ->whereIn('id', RiunionePartecipante::query()
                ->where('riunione_id', $riunione->id)
                ->whereNotNull('socio_id')
                ->select('socio_id'))
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where('email_opt_out', false)
            ->get();

        if ($destinatari->isNotEmpty()) {
            Notification::send($destinatari, new ConvocazioneRiunioneNotification($riunione));
        }

        $riunione->forceFill(['convocazione_inviata_at' => now()])->save();
        Annota::invio($riunione, 'Convocazione: '.$riunione->titolo, $destinatari->count());

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', "Convocazione dell'assemblea inviata a {$destinatari->count()} soci.")
            // Si prova lo stesso: la convocazione deve raggiungere tutti
            ->with('warning', ($guasti = $destinatari->filter->emailNonFunziona()->count()) > 0 ? "A {$guasti} di loro l'email probabilmente non arriva: convocali anche con una lettera." : null);
    }

    /**
     * Aggiorna lo stato di presenza di un partecipante (f.17).
     */
    public function aggiornaPresenza(Request $request, Riunione $riunione, RiunionePartecipante $partecipante): RedirectResponse
    {
        $this->authorize('registraPresenze', $riunione);

        abort_unless($partecipante->riunione_id === $riunione->id, 404);

        $validated = $request->validate([
            'stato' => ['required', 'in:'.implode(',', RiunionePartecipante::STATI)],
        ]);

        if (($motivo = $this->assemblea->motivoPresenzeBloccate($riunione)) !== null) {
            $ritorno = $request->input('ritorno') === 'appello' && $riunione->isAssemblea()
                ? route('riunioni.appello', array_merge(['riunione' => $riunione], $request->only(['search', 'filtro', 'page'])))
                : route('riunioni.show', $riunione);

            return redirect($ritorno)->with('error', $motivo);
        }

        $presente = $validated['stato'] === RiunionePartecipante::STATO_CONFERMATO;

        $partecipante->update([
            'stato' => $validated['stato'],
            'presente_at' => $presente ? ($partecipante->presente_at ?? now()) : null,
        ]);

        // Dall'appello si torna all'appello, con ricerca e pagina correnti
        if ($request->input('ritorno') === 'appello' && $riunione->isAssemblea()) {
            return redirect()
                ->route('riunioni.appello', array_merge(
                    ['riunione' => $riunione],
                    $request->only(['search', 'filtro', 'page'])
                ))
                ->with('success', $partecipante->nomeCompleto().($presente ? ' presente.' : ' non presente.'));
        }

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', 'Presenza aggiornata.');
    }

    /**
     * Registra/aggiorna l'esito della votazione su un punto dell'OdG (f.18).
     * Solo per riunioni svolte; un esito per punto (updateOrCreate).
     */
    public function registraVotazione(SalvaVotazioneRiunioneRequest $request, Riunione $riunione): RedirectResponse
    {
        if (! $riunione->isSvolta()) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'Le votazioni si registrano solo sulle riunioni svolte.');
        }

        $dati = $request->validated();

        // Il risultato del voto online non si riscrive a mano (issue #8)
        $esistente = VotazioneRiunione::query()
            ->where('riunione_id', $riunione->id)
            ->where('punto_indice', $dati['punto_indice'])
            ->first();

        if ($esistente?->isOnline()) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'Questo punto è stato votato online: il risultato non si modifica a mano.');
        }

        if ($riunione->sedutaAmmissione?->punto_indice === (int) $dati['punto_indice'] && $riunione->sedutaAmmissione->candidati()->exists()) {
            return redirect()->route('riunioni.ammissioni', $riunione)->with('warning', 'I voti sull\'ammissione dei soci si registrano qui, insieme agli esiti.');
        }

        // In assemblea l'esito discende dai numeri e dalla maggioranza del
        // punto; "rinviato" resta una scelta della presidenza
        // Chi è in conflitto sul punto non vota e non conta nella base (issue #11)
        $inConflitto = app(ConflittiService::class)->presentiInConflitto($riunione, (int) $dati['punto_indice']);
        $votanti = $dati['favorevoli'] + $dati['contrari'] + $dati['astenuti'];

        if ($riunione->isAssemblea()) {
            $presentiTotali = $this->assemblea->quorum($riunione)['presenti'];
            $presenti = $presentiTotali - $inConflitto;

            if ($presentiTotali > 0 && $votanti > $presenti) {
                return redirect()
                    ->route('riunioni.show', $riunione)
                    ->with('error', "I voti espressi ({$votanti}) superano i presenti che possono votare sul punto ({$presenti}).");
            }

            if ($dati['esito'] !== VotazioneRiunione::ESITO_RINVIATO) {
                $dati['esito'] = $this->assemblea->esito(
                    $riunione->maggioranzaPunto((int) $dati['punto_indice']),
                    $dati['favorevoli'],
                    $dati['contrari'],
                    $presenti,
                );
            }
        } elseif ($inConflitto > 0) {
            $presenti = $riunione->partecipanti()->where('stato', RiunionePartecipante::STATO_CONFERMATO)->count() - $inConflitto;

            if ($votanti > $presenti) {
                return redirect()
                    ->route('riunioni.show', $riunione)
                    ->with('error', "I voti espressi ({$votanti}) superano i presenti che possono votare sul punto ({$presenti}): chi è in conflitto non vota.");
            }
        }

        $votazione = VotazioneRiunione::updateOrCreate(
            [
                'riunione_id' => $riunione->id,
                'punto_indice' => $dati['punto_indice'],
            ],
            [
                'associazione_id' => $riunione->associazione_id,
                'esito' => $dati['esito'],
                'favorevoli' => $dati['favorevoli'],
                'contrari' => $dati['contrari'],
                'astenuti' => $dati['astenuti'],
                'note' => $dati['note'] ?? null,
            ]
        );

        // La proposta dei soci legata al punto prende l'esito (issue #10)
        app(ProposteService::class)->daVotazione($votazione);

        return redirect()
            ->route('riunioni.show', $riunione)
            ->with('success', 'Esito della votazione registrato.');
    }

    /**
     * Genera una bozza di Verbale precompilato dalla riunione (f.18):
     * data, presenti, punti dell'OdG ed esiti delle votazioni. Numerazione
     * automatica per anno (modulo verbali esistente). Collega il verbale
     * alla riunione (riunioni.verbale_id) per il link nelle Decisioni.
     */
    public function generaVerbale(Riunione $riunione): RedirectResponse
    {
        $this->authorize('update', $riunione);

        if (! $riunione->isSvolta()) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'La bozza di verbale si genera solo dalle riunioni svolte.');
        }

        if ($riunione->verbale()->exists()) {
            return redirect()
                ->route('riunioni.show', $riunione)
                ->with('warning', 'Una bozza di verbale è già stata generata per questa riunione.');
        }

        $riunione->load([
            'partecipanti' => fn ($q) => $q->where('stato', RiunionePartecipante::STATO_CONFERMATO),
            // Il verbale elenca tutti i presenti, anche delle sedi fuori dal perimetro di chi lo genera
            'partecipanti.socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
            'partecipanti.utente',
            'votazioni' => fn ($q) => $q->orderBy('punto_indice'),
        ]);

        $verbale = DB::transaction(function () use ($riunione): Verbale {
            $anno = (int) $riunione->data_ora->year;

            $verbale = new Verbale([
                'titolo' => $riunione->titolo,
                'data_riunione' => $riunione->data_ora->toDateString(),
                'tipo_riunione' => $riunione->organoLabel(),
                'presenti' => $riunione->isAssemblea()
                    ? $this->presentiAssemblea($riunione)
                    : $this->elencoPresenti($riunione),
                'ordine_del_giorno' => $this->testoOrdineDelGiorno($riunione),
                'deliberazioni' => $this->testoDeliberazioni($riunione),
            ]);
            $verbale->associazione_id = $riunione->associazione_id;
            $verbale->anno = $anno;
            $verbale->numero = Verbale::prossimoNumero($anno);
            $verbale->save();

            $riunione->forceFill(['verbale_id' => $verbale->id])->save();

            return $verbale;
        });

        $allegato = app(AllegatoAmmissioni::class);
        if ($riunione->sedutaAmmissione?->completa() && $allegato->consentito()) {
            try {
                $allegato->allega($riunione->sedutaAmmissione, $verbale, auth()->id());
            } catch (Throwable $e) {
                // Il verbale c'è: l'allegato si può aggiungere dalla pagina delle ammissioni
                report($e);
            }
        }

        return redirect()
            ->route('verbali.index', ['edit' => $verbale->id])
            ->with('success', "Bozza di verbale n. {$verbale->numero_completo} generata dalla riunione. Rivedila e approvala.");
    }

    /**
     * Voto online nel verbale (issue #8): segreto, oppure palese con i nomi
     * dei soci per opzione (i voti espressi in sala restano solo nei totali).
     */
    private function dettaglioVotoOnline(VotazioneRiunione $votazione): string
    {
        if ($votazione->segreta) {
            return 'Votazione a scrutinio segreto con voto elettronico.';
        }

        $perOpzione = VotoRiunione::query()
            ->where('votazione_id', $votazione->id)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
            ->get()
            ->groupBy('opzione');

        $parti = [];
        foreach (VotoRiunione::OPZIONI as $opzione => $etichetta) {
            $nomi = $perOpzione->get($opzione, collect())->map(fn (VotoRiunione $v) => $v->socio?->nome_completo)->filter()->sort()->values();

            if ($nomi->isNotEmpty()) {
                $parti[] = "{$etichetta}: ".$nomi->implode(', ');
            }
        }

        return 'Voto palese online. '.($parti === [] ? 'Nessun voto online.' : implode('; ', $parti).'.');
    }

    /**
     * Presenti dell'assemblea per il verbale: aventi diritto, presenti e
     * quorum costitutivo, seguiti dall'elenco nominativo.
     */
    private function presentiAssemblea(Riunione $riunione): string
    {
        $quorum = $this->assemblea->quorum($riunione);

        // Etichetta della regola senza la spiegazione tra parentesi
        $regola = fn (array $stato): string => mb_strtolower((string) preg_replace('/\s*\(.*\)$/', '', $stato['etichetta']));

        $costituzione = match ($quorum['costituita_in']) {
            'prima' => sprintf('Assemblea validamente costituita in prima convocazione (%s, minimo %d presenti).', $regola($quorum['prima']), $quorum['prima']['minimo']),
            'seconda' => sprintf('Assemblea validamente costituita in seconda convocazione (%s, minimo %d presenti).', $regola($quorum['seconda']), $quorum['seconda']['minimo']),
            default => 'Quorum costitutivo non raggiunto.',
        };

        $righe = [
            "Aventi diritto al voto: {$quorum['aventi_diritto']}.",
            "Presenti con diritto di voto: {$quorum['presenti']} ({$quorum['presenti_in_persona']} di persona, {$quorum['deleghe']} per delega).",
            $costituzione,
            '',
            'Elenco dei presenti:',
            $this->elencoPresenti($riunione),
        ];

        $deleghe = DelegheService::queryValide($riunione)
            ->with([
                'delegante' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
                'delegato' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
            ])
            ->get();

        if ($deleghe->isNotEmpty()) {
            $righe[] = '';
            $righe[] = 'Deleghe:';

            foreach ($deleghe as $delega) {
                $righe[] = "{$delega->delegante?->nome_completo} rappresentato/a da {$delega->delegato?->nome_completo}";
            }
        }

        return implode("\n", $righe);
    }

    /**
     * Elenco dei presenti (partecipanti confermati) per il verbale.
     */
    private function elencoPresenti(Riunione $riunione): string
    {
        $nomi = $riunione->partecipanti
            ->map(function (RiunionePartecipante $p): string {
                $nome = $p->nomeCompleto();
                $ruolo = $p->carica_ruolo;

                return $ruolo ? "{$nome} ({$ruolo})" : $nome;
            })
            ->filter()
            ->values();

        return $nomi->isEmpty() ? 'Nessun partecipante confermato.' : $nomi->implode("\n");
    }

    /**
     * Testo dell'ordine del giorno numerato per il verbale.
     */
    private function testoOrdineDelGiorno(Riunione $riunione): string
    {
        $odg = is_array($riunione->odg) ? $riunione->odg : [];

        if ($odg === []) {
            return 'Nessun punto all\'ordine del giorno.';
        }

        $righe = [];

        foreach ($odg as $i => $punto) {
            $titolo = is_array($punto) ? (string) ($punto['punto'] ?? '') : (string) $punto;
            $descrizione = is_array($punto) ? trim((string) ($punto['descrizione'] ?? '')) : '';
            $riga = ($i + 1).'. '.$titolo;

            if ($descrizione !== '') {
                $riga .= ' — '.$descrizione;
            }

            $righe[] = $riga;
        }

        return implode("\n", $righe);
    }

    /**
     * Testo delle deliberazioni precompilato dagli esiti delle votazioni (f.18).
     */
    private function testoDeliberazioni(Riunione $riunione): string
    {
        $odg = is_array($riunione->odg) ? $riunione->odg : [];

        // Elezioni scrutinate (issue #9)
        $elezioni = $riunione->elezioni()
            ->whereIn('stato', [Elezione::STATO_SCRUTINIO, Elezione::STATO_PROCLAMATA])
            ->orderBy('created_at')
            ->get()
            ->map(fn (Elezione $elezione) => app(ElezioniService::class)->testoVerbale($elezione));

        $votati = $riunione->votazioni->pluck('punto_indice')->all();
        $testi = [];
        foreach (array_keys($odg) as $indice) {
            $testi[$indice] = app(ModelliDelibera::class)->perPunto($riunione, (int) $indice);
        }
        $testi = array_filter($testi);

        if ($riunione->votazioni->isEmpty() && $elezioni->isEmpty() && $testi === []) {
            return 'Nessuna votazione registrata.';
        }

        // Conflitti di interesse dichiarati per punto (issue #11)
        $conflitti = $riunione->conflitti()
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
            ->get()
            ->groupBy('punto_indice');

        /** @var array<int, list<string>> $punti */
        $punti = [];

        foreach ($riunione->votazioni as $votazione) {
            $righe = [];
            $punto = $odg[$votazione->punto_indice] ?? null;
            $titolo = is_array($punto) ? (string) ($punto['punto'] ?? '') : 'Punto '.($votazione->punto_indice + 1);

            $maggioranza = $riunione->isAssemblea()
                ? match ($riunione->maggioranzaPunto($votazione->punto_indice)) {
                    'assoluta' => ', maggioranza assoluta',
                    'due_terzi' => ', maggioranza dei due terzi',
                    default => ', maggioranza semplice',
                }
            : '';

            $righe[] = sprintf(
                'Punto %d — %s: %s (favorevoli %d, contrari %d, astenuti %d%s).%s',
                $votazione->punto_indice + 1,
                $titolo,
                ucfirst($votazione->esito),
                $votazione->favorevoli,
                $votazione->contrari,
                $votazione->astenuti,
                $maggioranza,
                filled($votazione->note) ? ' '.$votazione->note : ''
            );

            if (isset($testi[$votazione->punto_indice])) {
                $righe[] = $testi[$votazione->punto_indice];
            }

            if ($votazione->isOnline()) {
                $righe[] = '   '.$this->dettaglioVotoOnline($votazione);
            }

            foreach ($conflitti->get($votazione->punto_indice, collect()) as $conflitto) {
                $righe[] = "   {$conflitto->socio?->nome_completo} dichiara un conflitto di interesse e non partecipa al voto"
                    .(filled($conflitto->motivazione) ? " ({$conflitto->motivazione})." : '.');
            }
            $punti[$votazione->punto_indice] = [...$punti[$votazione->punto_indice] ?? [], ...$righe];
        }

        // Punti con un testo pronto ma senza votazione registrata
        foreach (array_diff_key($testi, array_flip($votati)) as $indice => $testo) {
            $punti[$indice] = [sprintf('Punto %d — %s.', $indice + 1, (string) ($odg[$indice]['punto'] ?? '')), $testo];
        }
        ksort($punti);

        return implode("\n", array_merge(array_merge(...array_values($punti)), $elezioni->all()));
    }
}
