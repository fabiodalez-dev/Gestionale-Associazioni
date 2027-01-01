<?php

namespace App\Services\Iscrizioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\FirmaModulo;
use App\Models\IscrizioneDaConfermare;
use App\Models\Nucleo;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\ValoreCampoPersonalizzato;
use App\Services\Asd\AllegatiIscrizione;
use App\Services\FrontendPubblico\LinguaSito;
use App\Services\Moduli\DocumentiModulo;
use App\Services\Moduli\RegistroConsensi;
use App\Services\Moduli\RegoleCampo;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\TermineQuota;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Services\Soci\NumeroProgressivoService;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Mews\Purifier\Facades\Purifier;

/**
 * Form di iscrizione socio personalizzabile per tenant (PIANO-ISCRIZIONI
 * §Form personalizzabile), schema-driven da associazioni.iscrizione_form_config:
 *
 * - schema():  schema risolto (intro purificata, campi standard normalizzati,
 *              oggetti CampoPersonalizzato del tenant nell'ordine configurato);
 * - rules():   regole di validazione dinamiche (laravel-phone, codice fiscale,
 *              tipi reali dei campi personalizzati);
 * - salva():   transazione: crea il Socio ('In Attesa' o 'Attivo' a seconda
 *              della modalità), salva i valori dei campi personalizzati e la
 *              RichiestaIscrizione con lo snapshot di tutti i dati inviati;
 * - preparaConfermaOspite() / confermaOspite(): per gli ospiti senza account
 *              salva() parte solo dopo il clic sul link inviato all'email.
 *
 * Modalità ASD/SSD (fase 5): firma e certificato medico del modulo
 * (AllegatiIscrizione) non entrano mai in dati_form. Per gli ospiti restano
 * parcheggiati su disco privato con la riga IscrizioneDaConfermare e
 * passano al socio alla conferma.
 *
 * Nome, cognome ed email arrivano dall'account loggato (non dal form).
 */
class FormIscrizioneService
{
    /** Campi anagrafici della tabella soci esponibili nel form pubblico. */
    public const CAMPI_STANDARD = [
        'telefono',
        'codice_fiscale',
        'data_nascita',
        'indirizzo',
        'citta',
        'provincia',
        'cap',
        // issue #59: dati di nascita, ricavati dal codice fiscale se lasciati vuoti
        'sesso',
        'luogo_nascita',
        'provincia_nascita',
    ];

    /**
     * Default sensato quando iscrizione_form_config è assente
     * (stessa struttura dell'esempio nel piano).
     *
     * @var list<array{campo: string, visibile: bool, obbligatorio: bool}>
     */
    public const CAMPI_STANDARD_DEFAULT = [
        ['campo' => 'telefono', 'visibile' => true, 'obbligatorio' => true],
        ['campo' => 'codice_fiscale', 'visibile' => true, 'obbligatorio' => false],
        ['campo' => 'data_nascita', 'visibile' => true, 'obbligatorio' => true],
        ['campo' => 'indirizzo', 'visibile' => false, 'obbligatorio' => false],
        ['campo' => 'citta', 'visibile' => true, 'obbligatorio' => false],
        ['campo' => 'provincia', 'visibile' => false, 'obbligatorio' => false],
        ['campo' => 'cap', 'visibile' => false, 'obbligatorio' => false],
        ['campo' => 'sesso', 'visibile' => false, 'obbligatorio' => false],
        ['campo' => 'luogo_nascita', 'visibile' => false, 'obbligatorio' => false],
        ['campo' => 'provincia_nascita', 'visibile' => false, 'obbligatorio' => false],
    ];

    /** @var array<string, string> label italiane dei campi standard */
    public const LABELS = [
        'telefono' => 'Telefono',
        'codice_fiscale' => 'Codice fiscale',
        'data_nascita' => 'Data di nascita',
        'indirizzo' => 'Indirizzo',
        'citta' => 'Città',
        'provincia' => 'Provincia',
        'cap' => 'CAP',
        'sesso' => 'Sesso',
        'luogo_nascita' => 'Luogo di nascita',
        'provincia_nascita' => 'Provincia di nascita',
        // f.22 (piano "Gestione 2"): tutore per i soci minorenni
        'tutore_nome' => 'Nome del tutore',
        'tutore_telefono' => 'Telefono del tutore',
        'tutore_email' => 'Email del tutore',
        // Modalità ASD/SSD (fase 8)
        'tutore_codice_fiscale' => 'Codice fiscale del tutore',
        'iscritto_con' => 'Iscritto insieme a',
    ];

    /** Origine dei consensi: dove è stata compilata la domanda. */
    public const ORIGINE_MODULO = 'iscrizione_online';

    public const ORIGINE_API = 'api';

    /** Validità del link di conferma inviato agli ospiti, in ore. */
    public const ORE_VALIDITA_CONFERMA = 48;

    /** Email di conferma al massimo per indirizzo e associazione nelle 24 ore. */
    public const CONFERME_PER_INDIRIZZO = 3;

    public function __construct(
        private readonly NumeroProgressivoService $numeriProgressivi,
    ) {}

    /**
     * Ospite senza account: la richiesta non diventa subito un socio. I dati
     * validati restano in IscrizioneDaConfermare (cifrati, 48 ore) finché chi
     * ha compilato il modulo non conferma l'email con il link ricevuto; solo
     * allora confermaOspite() crea socio e richiesta come salva().
     *
     * Ritorna null quando non c'è nulla da confermare (email già di un socio o
     * con una richiesta in attesa, troppi invii verso lo stesso indirizzo):
     * il controller risponde comunque come per un invio riuscito.
     *
     * @param  array<string, mixed>  $dati  input validato con rules(ospite: true)
     *
     * @throws IscrizioneException
     */
    public function preparaConfermaOspite(array $dati, Associazione $associazione, ?string $ip, ?string $referral = null, ?string $userAgent = null): ?IscrizioneDaConfermare
    {
        if (! $associazione->iscrizioni()->iscrizioni_socio_aperte) {
            throw IscrizioneException::iscrizioniChiuse();
        }

        // Pulizia delle conferme scadute (anche senza scheduler attivo), una
        // riga alla volta: l'eliminazione del modello porta via anche i file
        // parcheggiati, una delete() via query li lascerebbe su disco
        IscrizioneDaConfermare::query()->withoutGlobalScopes()->where('scade_at', '<', now())
            ->lazyById(100)
            ->each(fn (IscrizioneDaConfermare $scaduta) => $scaduta->delete());

        // Firma e certificato non vanno in dati_form; sul percorso neutro
        // (null) non vengono salvati da nessuna parte
        [$dati, $campiAllegati] = AllegatiIscrizione::separa($dati);
        $dati['documenti'] = app(DocumentiModulo::class)->istantanea($associazione);
        // Il link di conferma può essere aperto in un altro browser
        $dati['lingua'] = LinguaSito::delModulo($associazione);

        $email = (string) ($dati['email'] ?? '');

        // Un familiare in attesa con questa email non blocca chi la possiede:
        // la conferma arriva a quell'indirizzo e la sua domanda prende il posto
        // di quella fatta da altri (salva())
        $occupataDaUnFamiliare = $this->domandaFamiliarePendente($associazione, $email) !== null;
        if (! $occupataDaUnFamiliare && ($this->richiestaPendenteOspite($associazione, $email) || $this->emailDiUnSocio($associazione, $email))) {
            Log::info('Iscrizione ospite: email già di un socio o con una richiesta in attesa, nessuna conferma inviata', [
                'associazione_id' => $associazione->id,
            ]);

            return null;
        }

        $chiave = 'iscrizione-conferma:'.$associazione->id.':'.sha1(mb_strtolower(trim($email)));
        if (RateLimiter::hit($chiave, 86400) > self::CONFERME_PER_INDIRIZZO) {
            Log::info('Iscrizione ospite: limite di email di conferma raggiunto', ['associazione_id' => $associazione->id]);

            return null;
        }

        $pendente = new IscrizioneDaConfermare([
            'associazione_id' => $associazione->id,
            'email' => $email,
            'dati_form' => $dati,
            'ip' => $ip,
            'referral_codice' => filled($referral) ? mb_substr(trim((string) $referral), 0, 50) : null,
            'scade_at' => now()->addHours(self::ORE_VALIDITA_CONFERMA),
        ]);
        $pendente->id = (string) Str::orderedUuid();

        // Firma e certificato parcheggiati nella cartella della riga, che li
        // porta via quando viene eliminata (o scade)
        $allegati = app(AllegatiIscrizione::class);
        if ($campiAllegati !== []) {
            $pendente->allegati = $allegati->parcheggia($associazione, $pendente->cartella(), $campiAllegati, $dati, $ip, $userAgent);
        }

        try {
            $pendente->save();
        } catch (\Throwable $e) {
            $allegati->pulisci($pendente->cartella());

            throw $e;
        }

        return $pendente;
    }

    /**
     * Link firmato e temporaneo per confermare l'email dell'ospite: punta al
     * modulo /a/{slug}/iscriviti con il parametro "conferma". Pagina di ritorno
     * e lingua viaggiano nel link: può essere aperto da un altro dispositivo.
     */
    public function linkConferma(IscrizioneDaConfermare $pendente, Associazione $associazione, ?string $ritorno = null): string
    {
        return URL::temporarySignedRoute('pubblico.iscriviti', $pendente->scade_at, array_filter([
            'associazione' => $associazione->slug,
            'conferma' => $pendente->id,
            'ritorno' => $ritorno,
            'lang' => app()->isLocale('it') ? null : app()->getLocale(),
        ]));
    }

    /**
     * Click sul link di conferma: la richiesta in sospeso diventa una
     * RichiestaIscrizione (e un socio "In Attesa", o attivo in modalità
     * diretta) con gli stessi controlli di salva(). La riga viene consumata
     * nella stessa transazione: un secondo clic non crea doppioni, mentre
     * un errore la lascia al suo posto fino alla scadenza.
     *
     * @throws IscrizioneException
     */
    public function confermaOspite(string $id, Associazione $associazione): RichiestaIscrizione
    {
        return DB::transaction(function () use ($id, $associazione): RichiestaIscrizione {
            // forAssociazione toglie lo scope di tenant e filtra per l'associazione
            // dello slug: chi apre il link può essere loggato nel back office di
            // un'altra associazione nello stesso browser
            $pendente = IscrizioneDaConfermare::query()
                ->forAssociazione($associazione->id)
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if ($pendente === null || $pendente->isScaduta()
                || IscrizioneDaConfermare::query()->withoutGlobalScopes()->whereKey($pendente->id)->delete() === 0) {
                throw IscrizioneException::confermaNonValida();
            }

            $richiesta = $this->salva(null, $pendente->dati_form, $associazione, $pendente->ip, $pendente->allegati);

            // Codice "porta un amico" catturato all'invio del modulo: il link può
            // essere aperto da un altro dispositivo, senza la sessione di allora
            $this->registraReferral($richiesta, $associazione, $pendente->referral_codice);

            return $richiesta;
        });
    }

    /**
     * Domanda dall'API con l'email già verificata altrove (#325): nasce subito
     * in attesa della delibera. Mai con l'iscrizione diretta, che creerebbe un
     * socio attivo e la sua quota senza che nessuno abbia confermato l'email.
     *
     * @param  array<string, mixed>  $dati  input validato con rules(ospite: true)
     *
     * @throws IscrizioneException
     */
    public function salvaVerificata(array $dati, Associazione $associazione, ?string $ip, ?string $referral): RichiestaIscrizione
    {
        if ($associazione->isIscrizioneDiretta()) {
            throw IscrizioneException::confermaNonValida();
        }
        // Prende il posto della domanda fatta da un familiare solo chi ha
        // dimostrato di possedere l'email aprendo il link
        if ($this->domandaFamiliarePendente($associazione, (string) ($dati['email'] ?? '')) !== null) {
            throw IscrizioneException::richiestaGiaInAttesa();
        }
        $dati['documenti'] = app(DocumentiModulo::class)->istantanea($associazione);
        $richiesta = $this->salva(null, $dati, $associazione, $ip);
        $this->registraReferral($richiesta, $associazione, $referral);

        return $richiesta;
    }

    private function registraReferral(RichiestaIscrizione $richiesta, Associazione $associazione, ?string $codice): void
    {
        if (blank($richiesta->referral_codice) && filled($codice)
            && Socio::withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('codice_referral', $codice)->exists()) {
            $richiesta->forceFill(['referral_codice' => $codice])->saveQuietly();
        }
    }

    /**
     * Schema risolto del form per il tenant.
     *
     * @return array{
     *     intro_html: ?string,
     *     campi_standard: list<array{campo: string, visibile: bool, obbligatorio: bool}>,
     *     campi_personalizzati: Collection<int, CampoPersonalizzato>
     * }
     */
    public function schema(Associazione $associazione): array
    {
        $config = $associazione->iscrizioni()->iscrizione_form_config ?? [];

        $introHtml = trim((string) ($config['intro_html'] ?? ''));

        return [
            'intro_html' => $introHtml === '' ? null : Purifier::clean($introHtml),
            'campi_standard' => $this->risolviCampiStandard($config),
            'campi_personalizzati' => $this->risolviCampiPersonalizzati($associazione, $config),
        ];
    }

    /**
     * Regole di validazione dinamiche costruite dallo schema risolto.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(Associazione $associazione, bool $ospite = false, ?string $dataNascita = null): array
    {
        $schema = $this->schema($associazione);
        $rules = [];

        // Ospite senza account: anagrafica e consenso privacy dal form
        if ($ospite) {
            $rules['nome'] = ['required', 'string', 'max:100'];
            $rules['cognome'] = ['required', 'string', 'max:100'];
            $rules['email'] = ['required', 'email', 'max:255'];
            $rules['privacy'] = ['required', 'accepted'];
        }

        // Consensi aggiuntivi configurati dall'associazione (Moduli pubblici)
        $rules += app(RegistroConsensi::class)->regole($associazione);

        // Modalità ASD/SSD: firma e certificato medico, se richiesti
        $rules += app(AllegatiIscrizione::class)->regole($associazione);

        foreach ($schema['campi_standard'] as $riga) {
            if (! $riga['visibile']) {
                continue;
            }

            $rules[$riga['campo']] = array_merge(
                $riga['obbligatorio'] ? ['required'] : ['nullable'],
                $this->regoleCampoStandard($riga['campo'])
            );
        }

        // f.22 (piano "Gestione 2"): se il form raccoglie la data di nascita
        // e l'età dichiarata è < 18, il tutore diventa obbligatorio
        // (validazione dinamica sul valore inviato).
        if ($this->raccoglieDataNascita($schema)) {
            $tutoreObbligatorio = $this->isMinorenne($dataNascita);

            $rules['tutore_nome'] = [$tutoreObbligatorio ? 'required' : 'nullable', 'string', 'max:150'];
            $rules['tutore_telefono'] = [$tutoreObbligatorio ? 'required' : 'nullable', 'string', 'max:30', 'phone:INTERNATIONAL,IT'];
            $rules['tutore_email'] = [$tutoreObbligatorio ? 'required' : 'nullable', 'email', 'max:255'];
            // Modalità ASD/SSD (fase 8): codice fiscale del tutore, per le
            // ricevute intestate a chi paga, se l'associazione lo chiede
            $cfTutore = $this->codiceFiscaleTutore($associazione);
            if ($cfTutore !== AsdSettings::MODULO_NO) {
                $rules['tutore_codice_fiscale'] = [
                    $cfTutore === AsdSettings::MODULO_OBBLIGATORIA && $tutoreObbligatorio ? 'required' : 'nullable',
                    'string', 'max:16', 'codice_fiscale',
                ];
            }
        }

        // Modalità ASD/SSD (fase 8): familiari iscritti con lo stesso modulo
        $rules += $this->regoleFamiliari($associazione);

        $rules['custom_field'] = ['nullable', 'array'];

        foreach ($schema['campi_personalizzati'] as $campo) {
            // Checkbox mai required (non spuntata = non inviata), come nel legacy
            $obbligatorio = $campo->obbligatorio && $campo->tipo_campo !== 'checkbox';

            $rules['custom_field.'.$campo->id] = array_merge(
                $obbligatorio ? ['required'] : ['nullable'],
                RegoleCampo::perTipo($campo->tipo_campo, RegoleCampo::opzioni($campo->opzioni))
            );
        }

        return $rules;
    }

    /**
     * Codice fiscale del tutore nel modulo: 'no' senza modalità ASD,
     * altrimenti come impostato ('no', 'facoltativa', 'obbligatoria').
     */
    public function codiceFiscaleTutore(Associazione $associazione): string
    {
        $asd = $associazione->asd();

        return $asd->attiva ? $asd->cf_tutore_modulo : AsdSettings::MODULO_NO;
    }

    /**
     * Familiari che si possono aggiungere al modulo: 0 senza modalità ASD o
     * con l'impostazione a 0 (il modulo resta per una persona sola).
     */
    public function familiariAmmessi(Associazione $associazione): int
    {
        $asd = $associazione->asd();

        return $asd->attiva ? $asd->familiari_modulo : 0;
    }

    /**
     * Regole dei familiari: nome, cognome, email e data di nascita
     * obbligatori, codice fiscale facoltativo, certificato come per chi
     * compila. Nessuna regola (e quindi nessun familiare nei dati validati)
     * se l'associazione non li ammette.
     *
     * @return array<string, list<mixed>>
     */
    private function regoleFamiliari(Associazione $associazione): array
    {
        $massimo = $this->familiariAmmessi($associazione);
        if ($massimo < 1) {
            return [];
        }

        return [
            'familiari.*' => ['array'],
            // Solo indici interi: i certificati si parcheggiano per indice
            'familiari' => ['nullable', 'array', 'max:'.$massimo, function (string $attributo, mixed $valore, Closure $fallisci): void {
                if (is_array($valore) && array_filter(array_keys($valore), fn ($k) => ! is_int($k) || $k < 0) !== []) {
                    $fallisci(__('I familiari non sono validi: ricarica la pagina e compila di nuovo il modulo.'));
                }
            }],
            'familiari.*.nome' => ['required', 'string', 'max:100'],
            'familiari.*.cognome' => ['required', 'string', 'max:100'],
            'familiari.*.email' => ['required', 'email', 'max:255', 'distinct:ignore_case'],
            'familiari.*.data_nascita' => ['required', 'date', 'before:'.OraItaliana::oggi()->toDateString(), 'after:1900-01-01'],
            'familiari.*.codice_fiscale' => ['nullable', 'string', 'max:16', 'codice_fiscale', 'distinct:ignore_case'],
            // Obbligatoria con un familiare minorenne: erroriFamiliari()
            'privacy_familiari' => ['nullable', 'boolean'],
        ] + app(AllegatiIscrizione::class)->regoleFamiliari($associazione);
    }

    /**
     * Controlli dei familiari che dipendono da più campi insieme: con un
     * familiare minorenne chi compila (o il suo tutore) legge l'informativa
     * per lui e, se l'associazione chiede il codice fiscale del tutore, serve
     * quello di chi fa da tutore. Chiave del campo => messaggio.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public function erroriFamiliari(Associazione $associazione, array $input): array
    {
        $familiari = is_array($input['familiari'] ?? null) ? $input['familiari'] : [];
        $conMinorenni = collect($familiari)->contains(function (mixed $familiare): bool {
            $nascita = is_array($familiare) ? ($familiare['data_nascita'] ?? null) : null;

            return is_string($nascita) && strtotime($nascita) !== false && $this->isMinorenne($nascita);
        });
        if (! $conMinorenni || $this->familiariAmmessi($associazione) < 1) {
            return [];
        }

        $errori = [];
        if (! filter_var($input['privacy_familiari'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $errori['privacy_familiari'] = __('Per iscrivere un familiare minorenne dichiara di aver letto l\'informativa sulla privacy anche per lui, come genitore o tutore.');
        }

        // Chi compila minorenne: il tutore è il suo, già chiesto in rules()
        $nascita = $input['data_nascita'] ?? null;
        $compilatoreMinore = is_string($nascita) && strtotime($nascita) !== false && $this->isMinorenne($nascita);
        $codiceFiscale = $input['codice_fiscale'] ?? null;
        if ($this->codiceFiscaleTutore($associazione) === AsdSettings::MODULO_OBBLIGATORIA && ! $compilatoreMinore
            && (! is_string($codiceFiscale) || trim($codiceFiscale) === '')) {
            $chiedeCodice = collect($this->schema($associazione)['campi_standard'])
                ->contains(fn (array $riga): bool => $riga['campo'] === 'codice_fiscale' && $riga['visibile']);
            $errori += $chiedeCodice
                ? ['codice_fiscale' => __('Serve il tuo codice fiscale: sei il tutore dei familiari minorenni.')]
                : ['familiari' => __('Per iscrivere un familiare minorenne serve il codice fiscale del tutore, che questo modulo non chiede: rivolgiti alla segreteria.')];
        }

        return $errori;
    }

    /**
     * Salva la richiesta di iscrizione in transazione.
     *
     * Modalità 'preiscrizione': Socio "In Attesa", richiesta in_attesa
     * (l'admin approva/rifiuta). Modalità 'diretta': Socio "Attivo",
     * account collegato subito, richiesta già approvata (gestita_da null).
     *
     * @param  array<string, mixed>  $dati  input validato con rules() (snapshot in dati_form, senza firma e certificato)
     * @param  ?string  $ip  IP da registrare con i consensi (default: richiesta corrente; per le
     *                       conferme degli ospiti quello dell'invio del modulo)
     * @param  ?array<string, mixed>  $allegati  firma e certificato già parcheggiati (conferma di un ospite)
     *
     * @throws IscrizioneException
     */
    public function salva(?Account $account, array $dati, ?Associazione $associazione = null, ?string $ip = null, ?array $allegati = null): RichiestaIscrizione
    {
        [$dati, $campiAllegati] = AllegatiIscrizione::separa($dati);

        $associazione ??= Associazione::query()->findOrFail($account?->associazione_id);

        if (! $associazione->iscrizioni()->iscrizioni_socio_aperte) {
            throw IscrizioneException::iscrizioniChiuse();
        }

        if ($account !== null && $account->socio_id !== null) {
            throw IscrizioneException::giaSocio();
        }

        // Anagrafica: dall'account se presente, dal form per gli ospiti
        $nome = $account->nome ?? (string) ($dati['nome'] ?? '');
        $cognome = $account->cognome ?? (string) ($dati['cognome'] ?? '');
        $email = $account->email ?? (string) ($dati['email'] ?? '');

        // Domanda in attesa fatta da un altro per questa email, come suo
        // familiare: chi arriva qui ha dimostrato di possedere l'email, quindi
        // la sua domanda la sostituisce (salvaInTransazione)
        $domandaFamiliare = $this->domandaFamiliarePendente($associazione, $email);

        // Una sola richiesta in_attesa per account; per gli ospiti il
        // dedup è sull'email del socio preiscritto
        $pendente = $account !== null
            ? RichiestaIscrizione::query()
                ->forAssociazione($associazione->id)
                ->inAttesa()
                ->where('account_id', $account->id)
                ->exists()
            : $domandaFamiliare === null && $this->richiestaPendenteOspite($associazione, $email);

        if ($pendente) {
            throw IscrizioneException::richiestaGiaInAttesa();
        }

        // Email già appartenente a un socio del tenant → messaggio amichevole
        // (il vincolo unique(associazione_id, email) lo bloccherebbe comunque)
        if ($domandaFamiliare === null && $this->emailDiUnSocio($associazione, $email)) {
            // Qui arriva solo chi ha dimostrato di possedere l'email: l'account
            // autenticato, oppure l'ospite che ha aperto il link di conferma
            // (l'invio anonimo risponde in modo neutro in preparaConfermaOspite).
            // Il messaggio esplicito quindi non rivela nulla a terzi.
            throw IscrizioneException::emailGiaSocio();
        }

        $schema = $this->schema($associazione);

        // Firma e certificato inviati con questa richiesta (iscrizione con
        // account): parcheggiati ora, copiati al socio nella transazione
        $servizioAllegati = app(AllegatiIscrizione::class);
        $parcheggio = null;
        if ($allegati === null && $campiAllegati !== []) {
            $parcheggio = $servizioAllegati->cartellaTemporanea($associazione);
            $allegati = $servizioAllegati->parcheggia($associazione, $parcheggio, $campiAllegati, $dati, $ip ?? request()->ip(), request()->userAgent());
        }

        try {
            return $this->salvaInTransazione($account, $associazione, $dati, $schema, $nome, $cognome, $email, $ip, $allegati, $domandaFamiliare);
        } finally {
            if ($parcheggio !== null) {
                $servizioAllegati->pulisci($parcheggio);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $dati
     * @param  array{intro_html: ?string, campi_standard: list<array{campo: string, visibile: bool, obbligatorio: bool}>, campi_personalizzati: Collection<int, CampoPersonalizzato>}  $schema
     * @param  ?array<string, mixed>  $allegati
     */
    private function salvaInTransazione(?Account $account, Associazione $associazione, array $dati, array $schema, string $nome, string $cognome, string $email, ?string $ip, ?array $allegati, ?RichiestaIscrizione $domandaFamiliare = null): RichiestaIscrizione
    {
        return DB::transaction(function () use ($account, $associazione, $dati, $schema, $nome, $cognome, $email, $ip, $allegati, $domandaFamiliare): RichiestaIscrizione {
            $diretta = $associazione->isIscrizioneDiretta();

            // L'ospite ha letto i documenti all'invio, non al clic sul link
            $documenti = $account === null ? (array) ($dati['documenti'] ?? []) : app(DocumentiModulo::class)->istantanea($associazione);
            // Dall'API l'IP è quello di un altro programma: vale solo quello
            // indicato, altrimenti resta vuoto
            $origine = ($dati['origine'] ?? null) === self::ORIGINE_API ? self::ORIGINE_API : self::ORIGINE_MODULO;
            $ip ??= $origine === self::ORIGINE_API ? null : request()->ip();
            $lingua = $account === null ? ($dati['lingua'] ?? null) : LinguaSito::delModulo($associazione);
            unset($dati['documenti'], $dati['origine'], $dati['lingua'], $dati[RegistroConsensi::CAMPO_DOCUMENTI]);

            if ($domandaFamiliare !== null) {
                $this->sostituisciDomandaFamiliare($domandaFamiliare);
            }

            $socio = Socio::create(array_merge(
                $this->anagraficaDalForm($schema, $dati),
                [
                    'associazione_id' => $associazione->id,
                    'numero_socio' => $this->numeriProgressivi->prossimoNumeroSocio($associazione->id),
                    'nome' => $nome,
                    'cognome' => $cognome,
                    'email' => $email,
                    'data_iscrizione' => OraItaliana::oggi()->toDateString(),
                    'stato' => $diretta ? Socio::STATO_ATTIVO : Socio::STATO_IN_ATTESA,
                    // Account: privacy accettata alla registrazione.
                    // Ospite: consenso esplicito richiesto dal form (checkbox required).
                    'privacy_consenso' => true,
                    'lingua' => $lingua,
                ]
            ));

            $this->salvaValoriCampiPersonalizzati($schema, $socio, $dati);

            if ($allegati !== null) {
                app(AllegatiIscrizione::class)->registra($socio, $allegati, self::ORIGINE_MODULO);
            }

            StoricoAttivitaSocio::create([
                'associazione_id' => $associazione->id,
                'socio_id' => $socio->id,
                'tipo_attivita' => 'Iscrizione',
                'descrizione' => ($diretta ? 'Iscrizione diretta ' : 'Richiesta di iscrizione inviata ')
                    .($origine === self::ORIGINE_API ? 'via API.' : 'dal form pubblico del sito.'),
                'data_attivita' => now(),
            ]);

            $richiesta = RichiestaIscrizione::create([
                'associazione_id' => $associazione->id,
                'account_id' => $account?->id,
                'socio_id' => $socio->id,
                'stato' => $diretta
                    ? RichiestaIscrizione::STATO_APPROVATA
                    : RichiestaIscrizione::STATO_IN_ATTESA,
                // I dati dei familiari stanno nelle loro domande: qui non
                // resterebbero dopo un rifiuto, né per chi è stato saltato
                'dati_form' => array_diff_key($dati, ['familiari' => true]),
                'gestita_at' => $diretta ? now() : null,
            ]);

            app(RegistroConsensi::class)->registra(
                $associazione, $socio, (array) ($dati['consensi'] ?? []), $origine, $ip,
                // Chi ha un account ha letto l'informativa registrandosi, non qui
                $account === null ? $documenti : array_diff_key($documenti, ['informativa' => true])
            );

            $account?->forceFill(array_merge(
                ['richiesta_socio_at' => now()],
                $diretta ? ['socio_id' => $socio->id] : []
            ))->save();

            // Modalità diretta: il socio è già attivo, quindi nasce subito
            // anche la quota associativa dell'anno (coerenza con /quote e
            // campagna rinnovi). Importo da tipo socio o associazione;
            // se non configurato la quota non viene creata.
            if ($diretta) {
                $this->quotaIscrizioneDiretta($associazione, $socio);
            }

            // Modalità ASD/SSD (fase 8): familiari iscritti con lo stesso modulo
            $this->iscriviFamiliari($associazione, $socio, $dati, $allegati, $ip, $documenti);

            return $richiesta;
        });
    }

    private function quotaIscrizioneDiretta(Associazione $associazione, Socio $socio): void
    {
        $importo = $socio->tipo_socio_id !== null
            ? ($socio->tipoSocio()->withoutGlobalScopes()->first()->costo_tessera ?? $associazione->costo_tessera)
            : $associazione->costo_tessera;

        if ($importo === null || (float) $importo <= 0) {
            return;
        }

        $quota = PaymentService::createQuotaForSocio($socio, (float) $importo, scadenza: app(TermineQuota::class)->ammissione($associazione, $socio->sede_id));

        // Come all'approvazione admin: senza token la pagina tessera
        // mostrerebbe "Da pagare" senza il pulsante "Paga ora"
        try {
            app(PaymentService::class)->generatePaymentToken($quota);
        } catch (\Throwable $e) {
            Log::warning('FormIscrizioneService: link pagamento non generato', ['quota_id' => $quota->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Familiari iscritti con lo stesso modulo (modalità ASD/SSD, fase 8):
     * ognuno diventa un socio "In attesa" con la sua richiesta da approvare,
     * tutti nel nucleo familiare di chi compila. Anche nell'iscrizione
     * diretta: l'email di un familiare non l'ha confermata nessuno, quindi
     * la segreteria la controlla prima di attivarlo. Per i familiari
     * minorenni il tutore è chi compila (o il suo tutore, se è minorenne
     * anche lui), che legge l'informativa e firma per loro come genitore o
     * tutore; per un maggiorenne chi compila non dà consensi. Un familiare
     * già socio (email o codice fiscale) o con una richiesta in attesa si
     * salta senza dirlo, come il modulo fa per chi compila.
     *
     * @param  array<string, mixed>  $dati
     * @param  ?array<string, mixed>  $allegati
     * @param  array<string, mixed>  $documenti  DocumentiModulo::istantanea()
     */
    private function iscriviFamiliari(Associazione $associazione, Socio $principale, array $dati, ?array $allegati, ?string $ip, array $documenti = []): int
    {
        // Familiari già validati all'invio con il limite di allora: si
        // registrano tutti anche se nel frattempo l'associazione l'ha ridotto
        $familiari = array_filter((array) ($dati['familiari'] ?? []), 'is_array');
        if ($familiari === []) {
            return 0;
        }

        // Età e tutore di chi compila dai dati validati all'invio: la scheda
        // non li ha se nel frattempo il campo è stato tolto dal modulo
        $dalModulo = fn (string $campo): ?string => is_string($dati[$campo] ?? null) && trim($dati[$campo]) !== ''
            ? trim($dati[$campo])
            : null;
        $principaleMinore = $this->isMinorenne($dalModulo('data_nascita') ?? $principale->data_nascita?->toDateString());
        $tutore = array_filter($principaleMinore
            ? [
                'tutore_nome' => $dalModulo('tutore_nome') ?? $principale->tutore_nome,
                'tutore_telefono' => $dalModulo('tutore_telefono') ?? $principale->tutore_telefono,
                'tutore_email' => $dalModulo('tutore_email') ?? $principale->tutore_email,
                'tutore_codice_fiscale' => strtoupper($dalModulo('tutore_codice_fiscale') ?? (string) $principale->tutore_codice_fiscale),
            ]
            : [
                'tutore_nome' => trim($principale->nome.' '.$principale->cognome),
                'tutore_telefono' => $principale->telefono,
                'tutore_email' => $principale->email,
                'tutore_codice_fiscale' => $principale->codice_fiscale,
            ], fn ($v) => filled($v));

        $nucleoId = null;
        $iscritti = 0;

        foreach ($familiari as $indice => $familiare) {
            $email = mb_strtolower(trim((string) ($familiare['email'] ?? '')));
            $codiceFiscale = strtoupper(trim((string) ($familiare['codice_fiscale'] ?? ''))) ?: null;

            $giaPresente = $email === ''
                || $this->emailDiUnSocio($associazione, $email)
                || $this->richiestaPendenteOspite($associazione, $email)
                || ($codiceFiscale !== null && Socio::withoutGlobalScopes()->withTrashed()
                    ->where('associazione_id', $associazione->id)->where('codice_fiscale', $codiceFiscale)->exists());
            if ($giaPresente) {
                Log::info('Iscrizione: familiare già socio o con una richiesta in attesa, saltato', ['associazione_id' => $associazione->id]);

                continue;
            }

            if ($nucleoId === null) {
                $nucleoId = $principale->nucleo_id ?? Nucleo::query()->create([
                    'associazione_id' => $associazione->id,
                    'nome' => mb_substr('Famiglia '.$principale->cognome, 0, 150),
                    'capofamiglia_id' => $principale->id,
                ])->id;
                $principale->forceFill(['nucleo_id' => $nucleoId])->save();
            }

            $dataNascita = (string) ($familiare['data_nascita'] ?? '');
            $minore = $this->isMinorenne($dataNascita);

            $anagrafica = [
                'nome' => trim((string) ($familiare['nome'] ?? '')),
                'cognome' => trim((string) ($familiare['cognome'] ?? '')),
                'email' => $email,
                'data_nascita' => Carbon::parse($dataNascita)->toDateString(),
                'codice_fiscale' => $codiceFiscale,
            ];
            if ($codiceFiscale !== null) {
                $anagrafica = array_merge($anagrafica, array_intersect_key(
                    app(CodiceFiscaleDecoder::class)->compila($anagrafica),
                    array_flip(CodiceFiscaleDecoder::CAMPI)
                ));
            }

            $socio = Socio::create(array_merge($anagrafica, $minore ? $tutore : [], [
                'associazione_id' => $associazione->id,
                'numero_socio' => $this->numeriProgressivi->prossimoNumeroSocio($associazione->id),
                'data_iscrizione' => OraItaliana::oggi()->toDateString(),
                'stato' => Socio::STATO_IN_ATTESA,
                // Informativa accettata da chi compila solo per i minorenni, come tutore
                'privacy_consenso' => $minore,
                'lingua' => $principale->lingua,
                'nucleo_id' => $nucleoId,
            ]));

            if ($minore) {
                $registro = app(RegistroConsensi::class);
                $registro->registraInformativa($associazione, $socio, 'iscrizione_online', $ip, $documenti['informativa'] ?? null);
                $registro->registraStatuto($associazione, $socio, (array) ($dati['consensi'] ?? []), 'iscrizione_online', $ip, $documenti['statuto'] ?? null);
            }

            if ($allegati !== null) {
                // La firma di chi compila vale per i familiari minorenni, come
                // genitore o tutore; i maggiorenni firmano per sé
                $perFamiliare = array_filter([
                    'firma' => $minore ? ($allegati['firma'] ?? null) : null,
                    'certificato' => $allegati['familiari'][$indice]['certificato'] ?? null,
                    'cartella' => $allegati['cartella'] ?? null,
                ]);
                if (isset($perFamiliare['firma']) || isset($perFamiliare['certificato'])) {
                    app(AllegatiIscrizione::class)->registra($socio, $perFamiliare, 'iscrizione_online', FirmaModulo::IN_QUALITA_TUTORE);
                }
            }

            StoricoAttivitaSocio::create([
                'associazione_id' => $associazione->id,
                'socio_id' => $socio->id,
                'tipo_attivita' => 'Iscrizione',
                'descrizione' => 'Richiesta di iscrizione dal form pubblico del sito, insieme a '.$principale->nome.' '.$principale->cognome.'.',
                'data_attivita' => now(),
            ]);

            RichiestaIscrizione::create([
                'associazione_id' => $associazione->id,
                'account_id' => null,
                'socio_id' => $socio->id,
                'stato' => RichiestaIscrizione::STATO_IN_ATTESA,
                'dati_form' => array_filter($anagrafica, fn ($v) => filled($v)) + [
                    'iscritto_con' => trim($principale->nome.' '.$principale->cognome).' (n. '.$principale->numero_socio.')',
                ],
            ]);
            $iscritti++;
        }

        return $iscritti;
    }

    /**
     * Domanda in attesa nata come familiare di un altro (senza account, con
     * "iscritto_con") per un socio ancora "In attesa" con questa email.
     */
    private function domandaFamiliarePendente(Associazione $associazione, string $email): ?RichiestaIscrizione
    {
        if (trim($email) === '') {
            return null;
        }

        return RichiestaIscrizione::query()
            ->forAssociazione($associazione->id)
            ->inAttesa()
            ->whereNull('account_id')
            ->whereNotNull('dati_form->iscritto_con')
            ->whereHas('socio', fn ($s) => $s->withoutGlobalScopes()
                ->where('associazione_id', $associazione->id)
                ->where('stato', Socio::STATO_IN_ATTESA)
                ->where('email', mb_strtolower(trim($email))))
            ->first();
    }

    /**
     * La domanda fatta da un familiare lascia il posto a quella del titolare
     * dell'email: si chiude come rifiutata e la scheda in attesa si elimina,
     * come al rifiuto in segreteria. Se nel frattempo è stata gestita, il
     * titolare trova l'email già usata.
     *
     * @throws IscrizioneException
     */
    private function sostituisciDomandaFamiliare(RichiestaIscrizione $domanda): void
    {
        $domanda = RichiestaIscrizione::query()->withoutGlobalScope('associazione')
            ->whereKey($domanda->id)->lockForUpdate()->first();
        if ($domanda === null || ! $domanda->isInAttesa()) {
            throw IscrizioneException::emailGiaSocio();
        }

        $socioId = $domanda->socio_id;
        $domanda->forceFill([
            'stato' => RichiestaIscrizione::STATO_RIFIUTATA,
            'motivo_rifiuto' => RichiestaIscrizione::MOTIVO_SOSTITUITA,
            'socio_id' => null,
            'gestita_at' => now(),
        ])->save();

        if ($socioId !== null) {
            Socio::allTenants()->withTrashed()->find($socioId)?->forceDelete();
        }
    }

    /**
     * Richiesta in attesa di un ospite con questa email (dedup sul preiscritto).
     */
    private function richiestaPendenteOspite(Associazione $associazione, string $email): bool
    {
        return RichiestaIscrizione::query()
            ->forAssociazione($associazione->id)
            ->inAttesa()
            ->whereHas('socio', fn ($s) => $s->withoutGlobalScopes()
                ->where('associazione_id', $associazione->id)
                ->where('email', $email))
            ->exists();
    }

    /**
     * Email già di un socio del tenant (vincolo unique(associazione_id, email)).
     */
    private function emailDiUnSocio(Associazione $associazione, string $email): bool
    {
        return Socio::withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('email', $email)
            ->exists();
    }

    // ------------------------------------------------------------------
    // Risoluzione schema
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $config
     * @return list<array{campo: string, visibile: bool, obbligatorio: bool}>
     */
    private function risolviCampiStandard(array $config): array
    {
        $configurati = $config['campi_standard'] ?? null;

        if (! is_array($configurati) || $configurati === []) {
            $configurati = self::CAMPI_STANDARD_DEFAULT;
        }

        $campi = [];
        $visti = [];

        foreach ($configurati as $riga) {
            $campo = is_array($riga) ? ($riga['campo'] ?? null) : null;

            // Whitelist anti-tamper: solo i campi anagrafici esponibili, senza duplicati
            if (! is_string($campo) || ! in_array($campo, self::CAMPI_STANDARD, true) || isset($visti[$campo])) {
                continue;
            }

            $visti[$campo] = true;
            $campi[] = [
                'campo' => $campo,
                'visibile' => (bool) ($riga['visibile'] ?? false),
                'obbligatorio' => (bool) ($riga['obbligatorio'] ?? false),
            ];
        }

        return $campi;
    }

    /**
     * Oggetti CampoPersonalizzato del tenant nell'ordine configurato
     * (gli id di altri tenant o inesistenti sono scartati).
     *
     * @param  array<string, mixed>  $config
     * @return Collection<int, CampoPersonalizzato>
     */
    private function risolviCampiPersonalizzati(Associazione $associazione, array $config): Collection
    {
        $ids = array_values(array_filter(
            is_array($config['campi_personalizzati'] ?? null) ? $config['campi_personalizzati'] : [],
            'is_string'
        ));

        if ($ids === []) {
            return new Collection;
        }

        return CampoPersonalizzato::query()
            ->forAssociazione($associazione->id)
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (CampoPersonalizzato $campo) => array_search($campo->id, $ids, true))
            ->values()
            ->toBase();
    }

    // ------------------------------------------------------------------
    // Regole di validazione
    // ------------------------------------------------------------------

    /**
     * @return list<mixed>
     */
    private function regoleCampoStandard(string $campo): array
    {
        return match ($campo) {
            'telefono' => ['string', 'max:20', 'phone:INTERNATIONAL,IT'],
            'codice_fiscale' => ['string', 'max:16', 'codice_fiscale'],
            'data_nascita' => ['date', 'before:'.OraItaliana::oggi()->toDateString()],
            'indirizzo' => ['string', 'max:255'],
            'citta' => ['string', 'max:100'],
            'provincia' => ['string', 'size:2', 'alpha'],
            'cap' => ['digits:5'],
            'sesso' => ['in:M,F,m,f'],
            'luogo_nascita' => ['string', 'max:100'],
            'provincia_nascita' => ['string', 'size:2', 'alpha'],
            default => ['string', 'max:255'],
        };
    }

    /**
     * Lo schema del form raccoglie la data di nascita? (f.22)
     *
     * @param  array{campi_standard: list<array{campo: string, visibile: bool, obbligatorio: bool}>}  $schema
     */
    public function raccoglieDataNascita(array $schema): bool
    {
        foreach ($schema['campi_standard'] as $riga) {
            if ($riga['campo'] === 'data_nascita' && $riga['visibile']) {
                return true;
            }
        }

        return false;
    }

    /**
     * La data di nascita dichiarata corrisponde a un'età < 18? (f.22)
     */
    public function isMinorenne(?string $dataNascita): bool
    {
        if ($dataNascita === null || trim($dataNascita) === '') {
            return false;
        }

        try {
            return Carbon::parse($dataNascita)->diffInYears(OraItaliana::oggi()) < 18;
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Persistenza
    // ------------------------------------------------------------------

    /**
     * Attributi anagrafici del socio dai soli campi standard VISIBILI dello
     * schema (anti-tamper: l'input dei campi nascosti viene ignorato).
     *
     * @param  array{campi_standard: list<array{campo: string, visibile: bool, obbligatorio: bool}>}  $schema
     * @param  array<string, mixed>  $dati
     * @return array<model-property<Socio>, mixed>
     */
    private function anagraficaDalForm(array $schema, array $dati): array
    {
        $anagrafica = [];

        foreach ($schema['campi_standard'] as $riga) {
            if (! $riga['visibile']) {
                continue;
            }

            $campo = $riga['campo'];
            $valore = $dati[$campo] ?? null;

            if (is_string($valore)) {
                $valore = trim($valore);
                $valore = $valore === '' ? null : $valore;
            }

            if (is_string($valore) && in_array($campo, ['codice_fiscale', 'provincia', 'sesso', 'provincia_nascita'], true)) {
                $valore = strtoupper($valore);
            }

            $anagrafica[$campo] = $valore;
        }

        // Issue #59: dal codice fiscale si ricavano data, sesso e luogo di
        // nascita, solo dove l'iscritto non ha scritto nulla (anche nei campi
        // non esposti dal modulo: il dato viene dal codice, non dall'input)
        if (filled($anagrafica['codice_fiscale'] ?? null)) {
            $anagrafica = array_merge(
                $anagrafica,
                array_intersect_key(
                    app(CodiceFiscaleDecoder::class)->compila($anagrafica),
                    array_flip(CodiceFiscaleDecoder::CAMPI)
                )
            );
        }

        // f.22: tutore dei soci minorenni (presente solo se lo schema
        // raccoglie la data di nascita — vedi rules())
        foreach (['tutore_nome', 'tutore_telefono', 'tutore_email', 'tutore_codice_fiscale'] as $campoTutore) {
            $valore = $dati[$campoTutore] ?? null;

            if (is_string($valore) && trim($valore) !== '') {
                $anagrafica[$campoTutore] = $campoTutore === 'tutore_codice_fiscale' ? strtoupper(trim($valore)) : trim($valore);
            }
        }

        return $anagrafica;
    }

    /**
     * Valori dei campi personalizzati configurati nello schema
     * (solo non vuoti, come nella preiscrizione legacy).
     *
     * @param  array{campi_personalizzati: Collection<int, CampoPersonalizzato>}  $schema
     * @param  array<string, mixed>  $dati
     */
    private function salvaValoriCampiPersonalizzati(array $schema, Socio $socio, array $dati): void
    {
        $valori = is_array($dati['custom_field'] ?? null) ? $dati['custom_field'] : [];

        foreach ($schema['campi_personalizzati'] as $campo) {
            $valore = $valori[$campo->id] ?? null;
            $valore = is_scalar($valore) ? trim((string) $valore) : '';

            if ($valore === '') {
                continue;
            }

            ValoreCampoPersonalizzato::create([
                'socio_id' => $socio->id,
                'campo_id' => $campo->id,
                'valore' => $valore,
            ]);
        }
    }
}
