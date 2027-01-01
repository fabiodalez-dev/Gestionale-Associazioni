<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\ApiV1\ApiClientContext;
use App\Services\Asd\CarnetSenzaIngressiException;
use App\Services\Asd\CarnetService;
use App\Services\Asd\EsitoScalo;
use App\Services\EventiVita\PresenzeSociService;
use App\Services\Prenotazioni\CheckinBigliettoService;
use App\Services\Tessere\CodiceCheckin;
use App\Services\Tessere\IdentificaSocio;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * REST API v1 — modulo eventi (consumata dalla pagina mobile di check-in).
 *
 * Autenticazione: middleware AuthenticateApiV1 (chiave api_keys o token
 * Sanctum), contesto in $request->attributes->get('api_client').
 * - Client scoped → solo eventi del tenant del client.
 * - Client globale (super_admin) → tutti i tenant; per il check-in il tenant
 *   è SEMPRE derivato dall'evento, non dalla credenziale.
 *
 * Gli scope globali Eloquent vengono bypassati (allTenants): lo scoping è
 * esplicito e deterministico, indipendente da sessioni web eventualmente attive.
 */
class EventoApiController extends Controller
{
    /** Una lettura fatta senza rete si può mandare entro questi giorni. */
    private const GIORNI_LETTURA = 30;

    /**
     * GET /api/v1/ — verifica della chiave API (usata dal setup della pagina check-in).
     */
    public function ping(Request $request): JsonResponse
    {
        $client = $this->client($request);

        return response()->json([
            'success' => true,
            'message' => 'API key valida.',
            'api_version' => 'v1',
            'globale' => $client->isGlobale(),
            'associazione' => $client->isGlobale()
                ? null
                : Associazione::query()->whereKey($client->associazioneId)->value('nome'),
        ]);
    }

    /**
     * GET /api/v1/eventi — lista paginata (permesso eventi:read).
     * Filtri: futuri=1, oggi=1, pubblici=1, stato_pubblicazione; page, limit (max 100, default 20).
     *
     * @response array{success: bool, total: int, page: int, limit: int, eventi: list<array{id: string, titolo: string, descrizione: string|null, data_evento: string, data_inizio: string, data_fine: string|null, luogo: string|null, latitudine: string|null, longitudine: string|null, stato_pubblicazione: string, solo_soci: bool, prezzo: string|null, capienza: int|null, posti_disponibili: int|null, iscrizioni_aperte: bool, prenotabile: bool, annullato: bool, rinviato: bool, rinviato_dal: string|null, avviso_cambio: string|null, url_pubblico: string|null, immagine_url: string|null, scheda_uscita: array<string, mixed>|null}>}
     */
    #[QueryParameter('futuri', '1: solo quelli ancora da iniziare', type: 'int')]
    #[QueryParameter('oggi', '1: solo quelli di oggi', type: 'int')]
    #[QueryParameter('pubblici', '1: solo quelli pubblicati e aperti a tutti, da mostrare su un sito', type: 'int')]
    #[QueryParameter('stato_pubblicazione', 'bozza, pubblicato o archiviato', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $client = $this->client($request);

        $stato = $request->query('stato_pubblicazione');
        if ($stato !== null && ! in_array($stato, Evento::STATI_PUBBLICAZIONE, true)) {
            return $this->error(400, 'invalid_stato', 'Valore di stato_pubblicazione non valido. Ammessi: '.implode(', ', Evento::STATI_PUBBLICAZIONE).'.');
        }

        // Un valore non capito darebbe anche bozze ed eventi riservati a chi li mostra a tutti
        $pubblici = filter_var($request->query('pubblici', '0'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($pubblici === null) {
            return $this->error(400, 'invalid_filter', 'Valore di pubblici non valido. Ammessi: 1, 0, true, false.');
        }

        $page = max(1, (int) $request->query('page', '1'));
        $limit = min(100, max(1, (int) $request->query('limit', '20')));

        $query = Evento::allTenants()
            ->when(! $client->isGlobale(), fn ($q) => $q->where('associazione_id', $client->associazioneId))
            ->when($stato !== null, fn ($q) => $q->where('stato_pubblicazione', $stato))
            ->when($pubblici, fn ($q) => $q->pubblici())
            ->when($request->query('futuri') === '1', fn ($q) => $q->where('data_evento', '>=', OraItaliana::adesso()))
            ->when($request->query('oggi') === '1', fn ($q) => $q->whereDate('data_evento', OraItaliana::adesso()->toDateString()));

        $total = (clone $query)->count();

        $eventi = $query
            ->with(['associazione:id,nome,slug,attiva,frontend_pubblico_attivo', 'media'])
            ->conPostiOccupati()
            ->orderByDesc('data_evento')
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'success' => true,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'eventi' => $eventi->map(fn (Evento $evento): array => $this->riga($evento) + ($client->isGlobale()
                ? ['associazione_id' => $evento->associazione_id, 'associazione_nome' => $evento->associazione?->nome] : []))->values(),
        ]);
    }

    /**
     * GET /api/v1/eventi/{id} — dettaglio evento (permesso eventi:read). L'elenco
     * dei partecipanti c'è solo con eventi.partecipanti:read, il loro numero sempre.
     *
     * @response array{success: bool, evento: array{id: string, titolo: string, descrizione: string|null, data_evento: string, data_inizio: string, data_fine: string|null, luogo: string|null, latitudine: string|null, longitudine: string|null, stato_pubblicazione: string, solo_soci: bool, prezzo: string|null, capienza: int|null, posti_disponibili: int|null, iscrizioni_aperte: bool, prenotabile: bool, annullato: bool, rinviato: bool, rinviato_dal: string|null, avviso_cambio: string|null, url_pubblico: string|null, immagine_url: string|null, scheda_uscita: array<string, mixed>|null}, partecipanti?: list<array{stato_partecipazione: string, data_conferma: string|null, socio_id: string, nome: string, cognome: string, numero_socio: string|null}>, totale_partecipanti: int}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        if (! $this->isValidUuid($id)) {
            return $this->error(400, 'invalid_id', 'ID evento non valido.');
        }

        $evento = $this->findEvento($this->client($request), $id);

        if (! $evento) {
            return $this->error(404, 'not_found', 'Evento non trovato.');
        }

        $partecipanti = EventoPartecipante::allTenants()
            ->where('evento_id', $evento->id)
            ->join('soci', 'soci.id', '=', 'eventi_partecipanti.socio_id')
            ->orderBy('soci.cognome')
            ->orderBy('soci.nome')
            ->get([
                'eventi_partecipanti.stato_partecipazione',
                'eventi_partecipanti.data_conferma',
                'eventi_partecipanti.socio_id',
                'soci.nome',
                'soci.cognome',
                'soci.numero_socio',
            ]);

        return response()->json([
            'success' => true,
            'evento' => $this->riga($evento),
            ...($this->puo($request, 'eventi.partecipanti:read') ? ['partecipanti' => $partecipanti->map(fn (EventoPartecipante $p) => [
                'stato_partecipazione' => $p->stato_partecipazione,
                // Ora italiana, come data_evento qui sopra
                'data_conferma' => OraItaliana::di($p->data_conferma)?->format('Y-m-d H:i:s'),
                'socio_id' => $p->socio_id,
                // nome/cognome/numero_socio arrivano dalla join su soci:
                // attributi dinamici, non colonne di eventi_partecipanti.
                'nome' => $p->getAttribute('nome'),
                'cognome' => $p->getAttribute('cognome'),
                'numero_socio' => $p->getAttribute('numero_socio'),
            ])->values()] : []),
            'totale_partecipanti' => $partecipanti->count(),
        ]);
    }

    /**
     * POST /api/v1/eventi/{id}/checkin — check-in di un socio o di un
     * biglietto (permesso eventi.checkin:write).
     *
     * Con `codice` si manda il testo così come l'ha letto lo scanner (il QR
     * della tessera o del biglietto, un codice PRN-…, un numero di tessera o
     * di socio): a riconoscerlo pensa il server, con le stesse regole di
     * tutti gli scanner del gestionale. Gli altri campi restano per chi sa già
     * che cosa manda.
     *
     * Con `letto_il` (data e ora ISO 8601) si dice quando è avvenuta una
     * lettura fatta senza rete e mandata dopo: l'ingresso porta quell'ora.
     *
     * Il check-in È la transizione a "Confermato": idempotente se il socio
     * risulta già Confermato (nessuna modifica, conserva la data_conferma
     * del primo ingresso).
     */
    public function checkin(Request $request, string $id): JsonResponse
    {
        if (! $this->isValidUuid($id)) {
            return $this->error(400, 'invalid_id', 'ID evento non valido.');
        }

        $evento = $this->findEvento($this->client($request), $id);

        if (! $evento) {
            return $this->error(404, 'not_found', 'Evento non trovato.');
        }

        if ($evento->isAnnullato()) {
            return $this->error(400, 'evento_annullato', 'Evento annullato: nessun check-in.');
        }

        // Da qui in poi il tenant è SEMPRE quello dell'evento
        // (rilevante per le chiavi globali).
        $associazioneId = $evento->associazione_id;

        $lettoIl = $this->lettoIl($request);
        if ($lettoIl === false) {
            return $this->error(400, 'letto_il_non_valido', 'L\'ora della lettura non è valida o è più vecchia di '.self::GIORNI_LETTURA.' giorni.');
        }

        $dati = $request->all();
        $codice = $request->input('codice');
        $conCodice = (is_string($codice) || is_int($codice)) && trim((string) $codice) !== '';
        if ($conCodice) {
            $letto = CodiceCheckin::classifica((string) $codice);
            if ($letto === null) {
                return $this->error(400, 'codice_non_riconosciuto', 'Codice non riconosciuto: non è una tessera né un biglietto.');
            }
            if ($letto['tipo'] === CodiceCheckin::BIGLIETTO) {
                return $this->checkinBiglietto($request, $evento, $letto['dati'], $lettoIl);
            }
            $dati = $letto['dati'];
        }

        $socioId = $this->risolviSocioId($dati, $associazioneId);

        if ($socioId === null) {
            return $conCodice ? $this->error(404, 'socio_not_found', 'Nessun socio con questa tessera o questo numero.') : $this->error(
                400,
                'missing_socio',
                'Socio non identificato. Fornisci socio_id, tessera_id, numero_tessera o numero_socio.'
            );
        }

        /** @var Socio|null $socio */
        $socio = Socio::allTenants()
            ->where('id', $socioId)
            ->where('associazione_id', $associazioneId)
            ->first();

        if (! $socio) {
            return $this->error(404, 'socio_not_found', 'Socio non trovato.');
        }

        if ($socio->stato !== Socio::STATO_ATTIVO) {
            return $this->error(
                400,
                'socio_not_active',
                "Il socio non è attivo (stato attuale: {$socio->stato}). Check-in rifiutato."
            );
        }

        // Certificato medico (modalità ASD, issue #83): stesso controllo degli
        // scanner del gestionale. Motivo e avvisi sono dati sanitari: solo a
        // una credenziale che può leggere i soci, le altre ricevono il rifiuto
        // generico come l'addetto al check-in (#74). Per un token personale
        // conta anche il proprietario: le abilities del token non superano i
        // suoi permessi (stesso controllo di AuthenticateApiV1)
        // Con l'ambito "solo lezioni" il certificato conta solo per le
        // lezioni dei corsi, che scalano anche il carnet (issue #83)
        $asd = Associazione::query()->find($associazioneId)?->corsi();
        $lezione = $asd !== null && $evento->isLezione();
        $certificato = $asd === null || $asd->certificatoPerCheckin($lezione);

        $identifica = app(IdentificaSocio::class);
        $giorno = IdentificaSocio::giornoLettura($evento, $lettoIl);
        $vedeSoci = $this->puo($request, 'soci:read');
        try {
            // Come gli scanner del gestionale: con le tessere tutte scadute non si entra
            $identifica->controllaTessera($socio, $giorno);
            if ($certificato) {
                $identifica->controllaCertificato($socio, $giorno);
            }
        } catch (SocioNonAmmessoException $e) {
            return $vedeSoci
                ? $this->error(400, $e->codice, $e->getMessage())
                : $this->error(400, SocioNonAmmessoException::NON_CONSENTITO, SocioNonAmmessoException::MESSAGGIO_NON_CONSENTITO);
        }
        $avvisi = $vedeSoci ? $identifica->avvisi($socio, $certificato, $giorno) : [];
        $carnet = app(CarnetService::class);

        try {
            $result = DB::transaction(function () use ($evento, $socio, $associazioneId, $lezione, $asd, $carnet, $lettoIl) {
                // Lezione: i carnet del socio si bloccano per primi, così un
                // check-in concorrente vede lo scalo di questo
                if ($lezione) {
                    $carnet->bloccaCarnet($socio);
                }

                // Stesso allineamento del check-in con la tessera da backoffice,
                // nella stessa transazione della partecipazione: la prenotazione
                // confermata dell'account collegato risulta arrivata per il posto
                // del socio (origine "api", annullata se il partecipante viene
                // rimosso o non è più Confermato). Idempotente.
                // Prima del lock sul partecipante: stesso ordine dei lock del
                // check-in con tessera (prenotazione, poi partecipante).
                app(PresenzeSociService::class)->segnaPrenotazioneDelSocio(
                    $evento,
                    $socio,
                    null,
                    Prenotazione::CHECKIN_ORIGINE_API,
                    $lettoIl,
                );

                /** @var EventoPartecipante|null $partecipazione */
                $partecipazione = EventoPartecipante::allTenants()
                    ->where('evento_id', $evento->id)
                    ->where('socio_id', $socio->id)
                    ->lockForUpdate()
                    ->first();

                $giaRegistrato = $partecipazione && $partecipazione->stato_partecipazione === EventoPartecipante::STATO_CONFERMATO;

                if ($giaRegistrato) {
                    // Confermato può venire anche dall'elenco partecipanti,
                    // senza check-in: lo scalo si valuta comunque (è
                    // idempotente, un ingresso già scalato non si riscala)
                } elseif ($partecipazione) {
                    $partecipazione->update([
                        'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                        'data_conferma' => $lettoIl ?? now(),
                    ]);
                } else {
                    EventoPartecipante::create([
                        'associazione_id' => $associazioneId,
                        'evento_id' => $evento->id,
                        'socio_id' => $socio->id,
                        'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                        'data_conferma' => $lettoIl ?? now(),
                        'note' => null,
                    ]);
                }

                $scalo = $lezione ? $carnet->scalaPerLezione($socio, $evento) : null;
                if ($scalo !== null && $scalo->senzaIngressi() && $asd->carnet_senza_ingressi === AsdSettings::CARNET_BLOCCO) {
                    // Annulla anche la partecipazione appena registrata
                    throw new CarnetSenzaIngressiException;
                }

                return ['already_checked_in' => $giaRegistrato, 'scalo' => $scalo];
            });
        } catch (CarnetSenzaIngressiException $e) {
            return $this->error(400, CarnetSenzaIngressiException::CODICE, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Errore check-in evento', [
                'evento_id' => $evento->id,
                'socio_id' => $socio->id,
                'exception' => $e->getMessage(),
            ]);

            return $this->error(500, 'db_error', 'Errore interno durante il check-in.');
        }

        $socioPayload = [
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'numero_socio' => $socio->numero_socio,
        ];

        /** @var EsitoScalo|null $scalo */
        $scalo = $result['scalo'];
        if ($scalo?->senzaIngressi()) {
            $avvisi[] = EsitoScalo::avvisoSenzaIngressi();
        }
        $extra = $avvisi !== [] ? ['avvisi' => $avvisi] : [];
        if ($scalo?->scalato() && $scalo->carnet !== null) {
            $extra['carnet'] = ['nome' => $scalo->carnet->nome, 'ingressi_residui' => $scalo->carnet->ingressi_residui];
        }

        if ($result['already_checked_in']) {
            return response()->json([
                'success' => true,
                'already_checked_in' => true,
                'message' => 'Socio già registrato a questo evento.',
                'socio' => $socioPayload,
            ] + $extra);
        }

        return response()->json([
            'success' => true,
            'already_checked_in' => false,
            'message' => trim('Check-in effettuato con successo. '.($scalo?->messaggio() ?? '')),
            'socio' => $socioPayload,
            'evento' => $evento->titolo,
        ] + $extra);
    }

    /**
     * Quando è avvenuta la lettura: null se è di adesso, false se il valore non
     * si può usare. Un telefono con l'orologio avanti non registra ingressi nel
     * futuro.
     */
    private function lettoIl(Request $request): CarbonInterface|false|null
    {
        $valore = $request->input('letto_il');
        if ($valore === null || $valore === '') {
            return null;
        }
        if (! is_string($valore) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $valore) !== 1) {
            return false;
        }
        try {
            $quando = CarbonImmutable::parse($valore)->setTimezone(config('app.timezone'))->startOfSecond();
        } catch (InvalidFormatException) {
            return false;
        }

        return match (true) {
            $quando->isFuture() => null,
            $quando->lt(now()->subDays(self::GIORNI_LETTURA)) => false,
            default => $quando,
        };
    }

    /** @param  array<string, string>  $identificativo */
    private function checkinBiglietto(Request $request, Evento $evento, array $identificativo, ?CarbonInterface $lettoIl): JsonResponse
    {
        $proprietario = $request->attributes->get('api_utente');
        $esito = app(CheckinBigliettoService::class)->registraPerEvento(
            $evento,
            $identificativo,
            $proprietario instanceof Utente ? $proprietario->id : null,
            $this->puo($request, 'soci:read'),
            $lettoIl,
        );

        return response()->json($esito->corpo, $esito->stato);
    }

    /**
     * «data_evento» esce da sempre come ora italiana senza fuso; «data_inizio»
     * è lo stesso momento con il fuso, come «data_fine».
     *
     * @return array<string, mixed>
     */
    private function riga(Evento $evento): array
    {
        $associazione = $evento->associazione;
        $liberi = $evento->postiDisponibili();

        return [
            'id' => $evento->id,
            'titolo' => $evento->titolo,
            'descrizione' => $evento->descrizione,
            'data_evento' => $evento->data_evento->format('Y-m-d H:i:s'),
            'data_inizio' => OraItaliana::istante($evento->data_evento)->toIso8601String(),
            'data_fine' => $evento->data_fine === null ? null : OraItaliana::istante($evento->data_fine)->toIso8601String(),
            'luogo' => $evento->luogo,
            'latitudine' => $evento->latitudine,
            'longitudine' => $evento->longitudine,
            'stato_pubblicazione' => $evento->stato_pubblicazione,
            'solo_soci' => $evento->solo_soci,
            'prezzo' => $evento->prezzo,
            'capienza' => $evento->capienza,
            // Null: senza limite
            'posti_disponibili' => $liberi,
            // L'interruttore scritto a mano; «prenotabile» tiene conto anche di date, annullo, pubblicazione e posti
            'iscrizioni_aperte' => $evento->iscrizioni_aperte,
            'prenotabile' => $evento->isPrenotabile() && ($liberi === null || $liberi > 0 || $evento->lista_attesa_attiva),
            'annullato' => $evento->isAnnullato(),
            'rinviato' => $evento->isRinviato(),
            'rinviato_dal' => $evento->rinviato_dal === null ? null : OraItaliana::istante($evento->rinviato_dal)->toIso8601String(),
            'avviso_cambio' => $evento->avviso_cambio,
            'url_pubblico' => $evento->stato_pubblicazione === Evento::STATO_PUBBLICATO && $associazione?->isVisibilePubblicamente()
                ? route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id]) : null,
            'immagine_url' => $evento->copertina(),
            'scheda_uscita' => $evento->schedaUscita(),
        ];
    }

    /** La credenziale ha anche questo permesso e, per un token, lo ha chi lo possiede. */
    private function puo(Request $request, string $permesso): bool
    {
        $proprietario = $request->attributes->get('api_utente');

        return $this->client($request)->hasPermesso($permesso)
            && (! $proprietario instanceof Utente || AuthenticateApiV1::proprietarioHaPermesso($proprietario, $permesso));
    }

    /**
     * Contesto del client autenticato, impostato da AuthenticateApiV1.
     */
    private function client(Request $request): ApiClientContext
    {
        $client = $request->attributes->get('api_client');

        if (! $client instanceof ApiClientContext) {
            abort(401);
        }

        return $client;
    }

    /**
     * Lookup evento: client scoped → vincolato al tenant del client;
     * client globale → solo per id.
     */
    private function findEvento(ApiClientContext $client, string $id): ?Evento
    {
        return Evento::allTenants()
            ->where('id', $id)
            ->when(! $client->isGlobale(), fn ($q) => $q->where('associazione_id', $client->associazioneId))
            ->first();
    }

    /**
     * Risoluzione del socio dal body, in ordine di priorità (parità legacy):
     * socio_id → tessera_id → numero_tessera (vince l'anno_validita più alto)
     * → numero_socio. Tutte le lookup sono vincolate al tenant dell'evento.
     *
     * @param  array<string, mixed>  $dati
     */
    private function risolviSocioId(array $dati, string $associazioneId): ?string
    {
        $socioId = $dati['socio_id'] ?? null;
        if (is_string($socioId) && $socioId !== '') {
            return $socioId;
        }

        $tesseraId = $dati['tessera_id'] ?? null;
        if (is_string($tesseraId) && $tesseraId !== '') {
            $found = Tessera::allTenants()
                ->where('id', $tesseraId)
                ->where('associazione_id', $associazioneId)
                ->value('socio_id');

            if ($found !== null) {
                return $found;
            }
        }

        $numeroTessera = $dati['numero_tessera'] ?? null;
        if ((is_string($numeroTessera) || is_numeric($numeroTessera)) && (string) $numeroTessera !== '') {
            $found = Tessera::allTenants()
                ->where('numero_tessera', (string) $numeroTessera)
                ->where('associazione_id', $associazioneId)
                ->orderByDesc('anno_validita')
                ->value('socio_id');

            if ($found !== null) {
                return $found;
            }
        }

        $numeroSocio = $dati['numero_socio'] ?? null;
        if ((is_string($numeroSocio) || is_numeric($numeroSocio)) && (string) $numeroSocio !== '') {
            $found = Socio::allTenants()
                ->where('numero_socio', (string) $numeroSocio)
                ->where('associazione_id', $associazioneId)
                ->value('id');

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function isValidUuid(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9-]{36}$/i', $id);
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => $message,
            'code' => $code,
        ], $status);
    }
}
