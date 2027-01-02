<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use App\Services\FrontendPubblico\LinguaSito;
use App\Services\PresenzeSede\AnonimizzaPresenzeService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\ArchivioDatiPersonali;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\ModalitaAsdAttiva;
use App\Support\OraItaliana;
use App\Support\Telefono;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Scout\Searchable;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\PersonalDataExport\ExportsPersonalData;
use Spatie\PersonalDataExport\PersonalDataSelection;

/**
 * Socio dell'associazione. Funziona anche da Authenticatable per la guard 'socio'
 * (area soci: login via email + password_hash, NULL = nessun accesso).
 */
class Socio extends Authenticatable implements ExportsPersonalData, HasLocalePreference, HasMedia, PasskeyUser
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use InteractsWithMedia;
    use NelPerimetroSede;
    use Notifiable;
    use PasskeyAuthenticatable;
    use Searchable;
    use SoftDeletes;

    /**
     * Ricevute lette in forceDeleting e annullate in forceDeleted.
     *
     * @var list<string>|null
     */
    protected ?array $documentiDaAnnullare = null;

    /**
     * Righe del registro delle modifiche lette in forceDeleting e pulite in forceDeleted.
     *
     * @var array<string, list<string>>
     */
    protected array $righeDaPulire = [];

    public const STATO_ATTIVO = 'Attivo';

    public const STATO_SOSPESO = 'Sospeso';

    public const STATO_RADIATO = 'Radiato';

    public const STATO_DECEDUTO = 'Deceduto';

    public const STATO_TRASFERITO = 'Trasferito';

    public const STATO_IN_ATTESA = 'In Attesa';

    public const STATO_IN_ATTESA_DI_PAGAMENTO = 'In Attesa di Pagamento';

    /** Domanda respinta con la scheda conservata (#260): non è mai entrato tra i soci. Lo assegna solo il rifiuto della domanda. */
    public const STATO_NON_AMMESSO = 'Non ammesso';

    public const STATI = [...self::STATI_ASSEGNABILI, self::STATO_NON_AMMESSO];

    /** Stati che si scelgono a mano, dai moduli e dalle importazioni. */
    public const STATI_ASSEGNABILI = [
        self::STATO_ATTIVO,
        self::STATO_SOSPESO,
        self::STATO_RADIATO,
        self::STATO_DECEDUTO,
        self::STATO_TRASFERITO,
        self::STATO_IN_ATTESA,
        self::STATO_IN_ATTESA_DI_PAGAMENTO,
    ];

    /**
     * Stati di chi non fa più parte dell'associazione (cessazione per
     * dimissioni/decadenza/espulsione → Radiato, decesso, trasferimento):
     * nessuna automazione verso il socio (solleciti, promemoria).
     */
    public const STATI_CESSATI = [
        self::STATO_RADIATO,
        self::STATO_DECEDUTO,
        self::STATO_TRASFERITO,
    ];

    /** Chi non fa parte dell'associazione, perché ne è uscito o non è stato ammesso: niente solleciti, squadre, prestiti o deleghe. */
    public const STATI_FUORI = [...self::STATI_CESSATI, self::STATO_NON_AMMESSO];

    /** Qualifica (modalità ASD/SSD, issue #83): socio con diritti associativi. */
    public const QUALIFICA_SOCIO = 'socio';

    /** Solo tesserato sportivo (atleta): fuori da libro soci, assemblee, elezioni e proposte. */
    public const QUALIFICA_TESSERATO = 'tesserato';

    public const QUALIFICA_SOCIO_TESSERATO = 'socio_tesserato';

    public const QUALIFICHE = [
        self::QUALIFICA_SOCIO => 'Socio',
        self::QUALIFICA_TESSERATO => 'Solo tesserato (atleta)',
        self::QUALIFICA_SOCIO_TESSERATO => 'Socio e tesserato',
    ];

    /** Account OpenID Connect scollegato (#500). */
    public const SENZA_OIDC = ['oidc_issuer' => null, 'oidc_sub' => null, 'oidc_email' => null];

    protected $table = 'soci';

    /** Errori di recapito dopo cui l'indirizzo è dato per non funzionante. */
    public const EMAIL_ERRORI_MASSIMI = 3;

    protected $fillable = [
        'associazione_id',
        'sede_id',
        'numero_socio',
        'nome',
        'cognome',
        'data_nascita',
        'sesso',
        'luogo_nascita',
        'provincia_nascita',
        'codice_catastale_nascita',
        'codice_fiscale',
        'email',
        'telefono',
        'indirizzo',
        'citta',
        'provincia',
        'cap',
        'data_iscrizione',
        'stato',
        'qualifica',
        'note',
        'privacy_consenso',
        'email_opt_out',
        'email_opt_out_token',
        'lingua',
        'tipo_socio_id',
        'categoria_socio_id',
        'nucleo_id',
        'tutore_nome',
        'tutore_telefono',
        'tutore_email',
        'tutore_codice_fiscale',
        'disponibilita',
        'volontario_attivo',
        'codice_referral',
        'password_hash',
    ];

    protected $hidden = [
        'password_hash',
        'password_reset_token',
        'rinnovo_token',
        'email_opt_out_token',
        'remember_token',
        'oidc_issuer',
        'oidc_sub',
        'oidc_email',
    ];

    /** @var list<string> attributi esclusi dall'activity log */
    protected array $activityLogExcept = [
        'password_hash',
        'email_opt_out_token',
        'oidc_issuer',
        'oidc_sub',
        'oidc_email',
    ];

    public function emailNonFunziona(): bool
    {
        return $this->email_errori >= self::EMAIL_ERRORI_MASSIMI;
    }

    /** Ha un indirizzo che funziona e non ha rifiutato le comunicazioni. */
    public function riceveEmail(): bool
    {
        return filled($this->email) && ! $this->email_opt_out && ! $this->emailNonFunziona();
    }

    /** Lingua delle email automatiche. */
    public function preferredLocale(): string
    {
        return LinguaSito::perEmail($this->associazione, $this->lingua);
    }

    /** @param  Builder<self>  $query */
    public function scopeAmmessi(Builder $query): void
    {
        $query->where('soci.stato', '!=', self::STATO_NON_AMMESSO);
    }

    /** @param  Builder<Socio>  $query */
    public function scopeEmailFunzionante(Builder $query): void
    {
        $query->where('soci.email_errori', '<', self::EMAIL_ERRORI_MASSIMI);
    }

    public function azzeraErroriEmail(): void
    {
        $this->forceFill(['email_errori' => 0, 'email_errore' => null, 'email_errore_il' => null]);
    }

    protected function casts(): array
    {
        return [
            'data_nascita' => 'date',
            'data_iscrizione' => 'date',
            'contattato_il' => 'datetime',
            'privacy_consenso' => 'boolean',
            'email_opt_out' => 'boolean',
            'email_errori' => 'integer',
            'email_errore_il' => 'datetime',
            'dati_ridotti_il' => 'datetime',
            'cessazione_da_registrare' => 'boolean',
            'ammesso_per_anno' => 'integer',
            'disponibilita' => 'array',
            'volontario_attivo' => 'boolean',
            'password_hash' => 'hashed',
            'password_reset_expires' => 'datetime',
            'rinnovo_token_expires' => 'datetime',
        ];
    }

    /**
     * Genera automaticamente il codice referral personale alla creazione
     * (f.23 — piano "Organizzazione 3", "porta un amico").
     */
    protected static function booted(): void
    {
        static::creating(function (self $socio) {
            if (empty($socio->codice_referral)) {
                $socio->codice_referral = self::generaCodiceReferral();
            }
        });

        // Calendario personale (#38): l'URL non sopravvive a un cambio o
        // azzeramento della password né al passaggio a uno stato sospeso,
        // cessato o comunque senza accesso all'area soci
        static::updated(function (self $socio): void {
            if ($socio->wasChanged('password_hash') || ($socio->wasChanged('stato') && $socio->statoChiudeCalendario())) {
                CalendarioFeedToken::revocaTutti($socio);
            }
            // Così «Password dimenticata» esclude anche chi avesse aggiunto la propria. Un sospeso entra ancora
            if ($socio->wasChanged('password_hash') || ($socio->wasChanged('stato') && ! in_array($socio->stato, self::STATI_CON_ACCESSO_AREA_SOCI, true))) {
                $socio->passkeys()->delete();
                self::togliNotifichePush($socio);
            }
        });
        // L'account del provider apre l'area soci: il collegamento cade quando la scheda può passare di
        // mano (nuova email), quando la password cambia o si azzera, e quando il socio non può più entrare
        static::updated(function (self $socio): void {
            if ($socio->wasChanged(['email', 'password_hash']) || ($socio->wasChanged('stato') && ! in_array($socio->stato, self::STATI_CON_ACCESSO_AREA_SOCI, true))) {
                self::togliOidc($socio);
            }
        });
        // Nel cestino terrebbe occupato l'account, e il socio non potrebbe collegarlo a una scheda nuova
        static::deleted(self::togliOidc(...));
        // Anche nel cestino: se la scheda torna, il telefono di prima non riprende da solo a ricevere avvisi
        static::deleted(self::togliNotifichePush(...));

        // Forma canonica del telefono per la ricerca globale (issue #73)
        static::saving(function (self $socio): void {
            $socio->telefono_normalizzato = Telefono::normalizza($socio->telefono);
            // Chi rientra ha di nuovo una scheda da conservare
            if ($socio->dati_ridotti_il !== null && $socio->isDirty('stato') && ! $socio->isCessato()) {
                $socio->dati_ridotti_il = null;
            }
            // Chi era rientrato ed esce di nuovo ha in registro solo la data vecchia: serve quella nuova
            if ($socio->exists && $socio->isDirty('stato')) {
                $socio->cessazione_da_registrare = $socio->isCessato()
                    && ($socio->cessazione_da_registrare || ! in_array($socio->getOriginal('stato'), self::STATI_CESSATI, true));
            }
            // Un indirizzo nuovo parte senza gli errori di quello vecchio
            if ($socio->exists && $socio->isDirty('email') && ! $socio->isDirty('email_errori')) {
                $socio->azzeraErroriEmail();
            }
        });

        // Eliminazione definitiva: i documenti del fascicolo vanno via con i loro file.
        // Il cascade del database non emette eventi Eloquent, quindi il file e la riga
        // media resterebbero senza un record a cui appartengono
        static::forceDeleting(function (self $socio): void {
            // Domanda rifiutata o account cancellato prima dell'ammissione o del pagamento, o scheda di chi
            // non è stato ammesso: non è mai stato socio, e il registro delle modifiche non ne conserva i
            // dati. Le righe collegate si leggono ora e si puliscono a DELETE riuscito
            $socio->righeDaPulire = in_array($socio->stato, [self::STATO_IN_ATTESA, self::STATO_IN_ATTESA_DI_PAGAMENTO, self::STATO_NON_AMMESSO], true)
                ? app(AnonimizzaSocio::class)->righeNelRegistro($socio) : [];

            $socio->documenti()->withoutGlobalScopes()->get()->each->forceDelete();

            // Le risposte ai moduli online con i loro file
            RispostaModulo::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()->each->delete();

            // I file delle abilitazioni
            Abilitazione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()->each->delete();

            // Stesso discorso per le immagini allegate ai messaggi delle discussioni
            DiscussioneMessaggio::eliminaAllegatiDelSocio($socio);

            // Quote, ricevute e attestati vanno via per cascade: si leggono
            // ora, i codici (#77) si annullano solo a DELETE riuscito
            $socio->documentiDaAnnullare = app(DocumentoVerificaService::class)->documentiDelSocio($socio);
        });

        // Dopo il DELETE: se fallisce (FK, eccezione in un altro listener) i
        // codici di ricevute e attestati di un socio che esiste ancora
        // restano validi. Dentro una transazione del chiamante seguono il
        // suo commit o rollback.
        static::forceDeleted(function (self $socio): void {
            app(DocumentoVerificaService::class)->annullaPerSocio($socio, $socio->documentiDaAnnullare);
            $socio->documentiDaAnnullare = null;

            foreach ($socio->righeDaPulire as $tipo => $ids) {
                app(AnonimizzaSocio::class)->pulisciRighe($tipo, $ids, $socio->associazione_id);
            }
            $socio->righeDaPulire = [];
            Accesso::cancellaDi($socio);
        });

        // Presenze in sede (issue #52): anonimizzate subito quando il socio
        // viene eliminato (anche solo nel cestino) o cessa (radiato, deceduto,
        // trasferito), da qualunque punto (CessazioneService, form, API).
        // Dopo il commit, così un rollback non anonimizza nulla.
        static::deleted(function (self $socio): void {
            DB::afterCommit(fn () => app(AnonimizzaPresenzeService::class)->anonimizzaSocio($socio));
        });
        static::updated(function (self $socio): void {
            if ($socio->wasChanged('stato') && $socio->isFuori()) {
                DB::afterCommit(fn () => app(AnonimizzaPresenzeService::class)->anonimizzaSocio($socio));
            }
        });
    }

    /** Nel database e non sul modello letto prima: un collegamento fatto nel frattempo cade anche lui. */
    private static function togliOidc(self $socio): void
    {
        self::allTenants()->withTrashed()->whereKey($socio->getKey())->whereNotNull('oidc_sub')->toBase()->update(self::SENZA_OIDC);
        $socio->forceFill(self::SENZA_OIDC)->syncOriginalAttributes(array_keys(self::SENZA_OIDC));
    }

    /** I telefoni del socio non ricevono più avvisi: chi ne ha perso uno cambia la password (#510). */
    private static function togliNotifichePush(self $socio): void
    {
        IscrizionePush::allTenants()->where('socio_id', $socio->id)->delete();
    }

    /**
     * Slug univoco (globale) usato nel link di invito /a/{slug}/iscriviti?ref=CODICE.
     */
    public static function generaCodiceReferral(): string
    {
        do {
            $codice = strtolower(Str::random(10));
        } while (self::allTenants()->withTrashed()->where('codice_referral', $codice)->exists());

        return $codice;
    }

    /**
     * La colonna password legacy si chiama password_hash.
     */
    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getAuthPassword(): string
    {
        return (string) $this->password_hash;
    }

    /**
     * La tabella soci non ha la colonna remember_token.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }

    public function getNomeCompletoAttribute(): string
    {
        return trim($this->nome.' '.$this->cognome);
    }

    /**
     * Impronta (sha256) del token "imposta password": nel DB viene salvata
     * solo questa, il token in chiaro vive soltanto nel link inviato via email.
     * Chi legge la tabella soci non può quindi usare i token pendenti.
     */
    public static function hashTokenReset(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Socio (di qualsiasi tenant) con un token "imposta password" pendente e
     * non scaduto che corrisponde a quello del link; null se non esiste.
     */
    public static function perTokenReset(string $token): ?self
    {
        if ($token === '') {
            return null;
        }

        $hash = self::hashTokenReset($token);

        /** @var self|null $socio */
        $socio = self::allTenants()
            ->where('password_reset_token', $hash)
            ->where('password_reset_expires', '>', now())
            ->first();

        // Confronto a tempo costante oltre al match SQL
        if ($socio === null || ! is_string($socio->password_reset_token) || ! hash_equals($socio->password_reset_token, $hash)) {
            return null;
        }

        return $socio;
    }

    public function isAttivo(): bool
    {
        return $this->stato === self::STATO_ATTIVO;
    }

    /**
     * Stati che danno accesso self-service all'area soci: chi è ancora in
     * attesa di approvazione o ha cessato di far parte dell'associazione
     * non è un socio e non deve entrare, anche se ha una password.
     * Sospeso e In Attesa di Pagamento restano dentro: devono poter
     * regolarizzare (pagare, leggere le comunicazioni).
     */
    public const STATI_CON_ACCESSO_AREA_SOCI = [
        self::STATO_ATTIVO,
        self::STATO_SOSPESO,
        self::STATO_IN_ATTESA_DI_PAGAMENTO,
    ];

    /** Alcuni telefoni mostrano solo questo: chi è in più associazioni deve riconoscerla. */
    public function getPasskeyUsername(): string
    {
        return $this->email.' ('.$this->associazione?->nome.')';
    }

    public function getPasskeyDisplayName(): string
    {
        return $this->nome_completo.' — '.$this->associazione?->nome;
    }

    public function puoAccedereAreaSoci(): bool
    {
        return ! $this->trashed()
            && $this->password_hash !== null
            && in_array($this->stato, self::STATI_CON_ACCESSO_AREA_SOCI, true);
    }

    /**
     * Legge documenti, testi e richieste dei soci, con la sua password o da un
     * account collegato: né cessato, né in attesa, né solo tesserato.
     */
    public function partecipaAllaVitaSociale(): bool
    {
        return ! $this->trashed()
            && in_array($this->stato, self::STATI_CON_ACCESSO_AREA_SOCI, true)
            && $this->isSocioEffettivo();
    }

    /**
     * Vero se lo stato attuale revoca il calendario personale: sospeso,
     * cessato o senza accesso all'area soci.
     */
    public function statoChiudeCalendario(): bool
    {
        return $this->stato === self::STATO_SOSPESO
            || $this->isCessato()
            || ! in_array($this->stato, self::STATI_CON_ACCESSO_AREA_SOCI, true);
    }

    /**
     * Vero se il socio è in uno stato di cessazione (STATI_CESSATI).
     */
    public function isCessato(): bool
    {
        return in_array($this->stato, self::STATI_CESSATI, true);
    }

    /** Vero se è cessato o non è mai stato ammesso (STATI_FUORI). */
    public function isFuori(): bool
    {
        return in_array($this->stato, self::STATI_FUORI, true);
    }

    /**
     * Stati fra cui scegliere nella scheda: quello che ha già resta valido.
     *
     * @return list<string>
     */
    public static function statiPer(?self $socio): array
    {
        return $socio?->stato === self::STATO_NON_AMMESSO ? self::STATI : self::STATI_ASSEGNABILI;
    }

    /**
     * @return BelongsTo<Sede, $this>
     */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /**
     * @return BelongsTo<TipoSocio, $this>
     */
    public function tipoSocio(): BelongsTo
    {
        return $this->belongsTo(TipoSocio::class, 'tipo_socio_id');
    }

    /**
     * @return BelongsTo<CategoriaSocio, $this>
     */
    public function categoriaSocio(): BelongsTo
    {
        return $this->belongsTo(CategoriaSocio::class, 'categoria_socio_id');
    }

    /**
     * Tesseramenti sportivi (federazioni ed enti, modalità ASD/SSD).
     *
     * @return HasMany<TesseramentoSportivo, $this>
     */
    public function tesseramentiSportivi(): HasMany
    {
        return $this->hasMany(TesseramentoSportivo::class, 'socio_id');
    }

    /**
     * Firme dei moduli pubblici (modalità ASD/SSD, fase 5).
     *
     * @return HasMany<FirmaModulo, $this>
     */
    public function firmeModulo(): HasMany
    {
        return $this->hasMany(FirmaModulo::class, 'socio_id');
    }

    /**
     * Soci con diritti associativi (libro soci, assemblee, elezioni,
     * proposte): esclusi i soli tesserati sportivi (issue #83). La qualifica
     * conta solo con la modalità ASD accesa: se viene spenta resta salvata
     * ma non esclude nessuno, come prima della modalità. Senza associazione
     * indicata vale quella corrente (tenant); nella vista globale del super
     * admin l'esclusione resta.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSociEffettivi($query, ?string $associazioneId = null)
    {
        $associazioneId ??= static::currentAssociazioneId();

        if ($associazioneId !== null && ! self::qualificaInUso($associazioneId)) {
            return $query;
        }

        return $query->where($query->qualifyColumn('qualifica'), '<>', self::QUALIFICA_TESSERATO);
    }

    /** Socio con diritti associativi (non solo tesserato sportivo, con la modalità ASD accesa). */
    public function isSocioEffettivo(): bool
    {
        if ($this->qualifica !== self::QUALIFICA_TESSERATO) {
            return true;
        }

        // Associazione già caricata: le sue impostazioni sono memorizzate sul modello
        if ($this->relationLoaded('associazione') && $this->associazione !== null) {
            return ! $this->associazione->asd()->attiva;
        }

        return ! self::qualificaInUso($this->associazione_id);
    }

    /**
     * La qualifica "tesserato" ha effetto solo con la modalità ASD accesa.
     * Letta una volta per richiesta e associazione (ModalitaAsdAttiva): nei
     * cicli su soci e deleghe non rilegge l'associazione per ogni socio.
     */
    private static function qualificaInUso(?string $associazioneId): bool
    {
        return ModalitaAsdAttiva::per($associazioneId);
    }

    /**
     * @return HasMany<Tessera, $this>
     */
    public function tessere(): HasMany
    {
        return $this->hasMany(Tessera::class, 'socio_id');
    }

    /**
     * Ultima tessera emessa (per data di emissione) — usata da lista e filtri.
     *
     * @return HasOne<Tessera, $this>
     */
    public function ultimaTessera(): HasOne
    {
        return $this->hasOne(Tessera::class, 'socio_id')->latestOfMany('data_emissione');
    }

    /**
     * Iscrizioni ai corsi (modalità ASD/SSD, issue #83).
     *
     * @return HasMany<IscrizioneCorso, $this>
     */
    public function iscrizioniCorso(): HasMany
    {
        return $this->hasMany(IscrizioneCorso::class, 'socio_id');
    }

    /**
     * Carnet di ingressi (modalità ASD/SSD, issue #83).
     *
     * @return HasMany<Carnet, $this>
     */
    public function carnet(): HasMany
    {
        return $this->hasMany(Carnet::class, 'socio_id');
    }

    /**
     * Schede istruttore collegate al socio (modalità ASD/SSD, fase 4).
     *
     * @return HasMany<Istruttore, $this>
     */
    public function istruttori(): HasMany
    {
        return $this->hasMany(Istruttore::class, 'socio_id');
    }

    /**
     * @return HasMany<Quota, $this>
     */
    public function quote(): HasMany
    {
        return $this->hasMany(Quota::class, 'socio_id');
    }

    /**
     * @return HasMany<DocumentoSocio, $this>
     */
    public function documenti(): HasMany
    {
        return $this->hasMany(DocumentoSocio::class, 'socio_id');
    }

    /**
     * @return HasMany<ValoreCampoPersonalizzato, $this>
     */
    public function valoriCampiPersonalizzati(): HasMany
    {
        return $this->hasMany(ValoreCampoPersonalizzato::class, 'socio_id');
    }

    /**
     * @return BelongsToMany<Tag, $this, SocioTag>
     */
    public function tags(): BelongsToMany
    {
        // Nota: niente withPivot('created_at') — la tabella pivot non ha updated_at
        // e dichiarare la colonna farebbe aggiungere entrambi i timestamp in attach/sync.
        // created_at è valorizzata dal default DB (useCurrent).
        return $this->belongsToMany(Tag::class, 'socio_tags', 'socio_id', 'tag_id')
            ->using(SocioTag::class);
    }

    /**
     * @return HasMany<EventoPartecipante, $this>
     */
    public function partecipazioni(): HasMany
    {
        return $this->hasMany(EventoPartecipante::class, 'socio_id');
    }

    /**
     * @return BelongsToMany<Evento, $this>
     */
    public function eventi(): BelongsToMany
    {
        return $this->belongsToMany(Evento::class, 'eventi_partecipanti', 'socio_id', 'evento_id')
            ->withPivot(['stato_partecipazione', 'data_conferma', 'note']);
    }

    /**
     * @return HasMany<StoricoAttivitaSocio, $this>
     */
    public function storicoAttivita(): HasMany
    {
        return $this->hasMany(StoricoAttivitaSocio::class, 'socio_id');
    }

    /**
     * Cessazioni formali registrate per il socio (f.15).
     *
     * @return HasMany<Cessazione, $this>
     */
    public function cessazioni(): HasMany
    {
        return $this->hasMany(Cessazione::class, 'socio_id');
    }

    /**
     * Cariche negli organi sociali (f.16).
     *
     * @return HasMany<Carica, $this>
     */
    public function cariche(): HasMany
    {
        return $this->hasMany(Carica::class, 'socio_id');
    }

    /**
     * Mansioni/competenze del volontario (f.2 — piano "Organizzazione 3").
     *
     * @return BelongsToMany<Mansione, $this>
     */
    public function mansioni(): BelongsToMany
    {
        return $this->belongsToMany(Mansione::class, 'socio_mansioni', 'socio_id', 'mansione_id')
            ->withTimestamps();
    }

    /**
     * Assegnazioni ai turni di volontariato (f.3 — piano "Organizzazione 3").
     *
     * @return HasMany<TurnoAssegnazione, $this>
     */
    public function turniAssegnazioni(): HasMany
    {
        return $this->hasMany(TurnoAssegnazione::class, 'socio_id');
    }

    /**
     * Prestiti di attrezzature (f.10 — piano "Organizzazione 3").
     *
     * @return HasMany<PrestitoAttrezzatura, $this>
     */
    public function prestitiAttrezzature(): HasMany
    {
        return $this->hasMany(PrestitoAttrezzatura::class, 'socio_id');
    }

    /** @return HasMany<RichiestaIscrizione, $this> */
    public function domandeIscrizione(): HasMany
    {
        return $this->hasMany(RichiestaIscrizione::class, 'socio_id');
    }

    /** Ha una domanda di iscrizione da decidere: l'esito passa da lì (#260). */
    public function domandaDaDecidere(): bool
    {
        return $this->domandeIscrizione()->where('stato', RichiestaIscrizione::STATO_IN_ATTESA)->exists();
    }

    /**
     * Richieste di iscrizione arrivate con il codice referral del socio
     * (classifica "ambasciatori", f.23 — piano "Organizzazione 3").
     *
     * @return HasMany<RichiestaIscrizione, $this>
     */
    public function iscrizioniReferral(): HasMany
    {
        return $this->hasMany(RichiestaIscrizione::class, 'referral_codice', 'codice_referral');
    }

    /**
     * Promemoria inviati al socio (rinnovi, documenti — f.3/f.23).
     *
     * @return HasMany<PromemoriaInviato, $this>
     */
    public function promemoriaInviati(): HasMany
    {
        return $this->hasMany(PromemoriaInviato::class, 'socio_id');
    }

    /**
     * @return HasMany<EmailLog, $this>
     */
    public function emailLogs(): HasMany
    {
        return $this->hasMany(EmailLog::class, 'socio_id');
    }

    /**
     * @return HasMany<EmailQueue, $this>
     */
    public function emailInCoda(): HasMany
    {
        return $this->hasMany(EmailQueue::class, 'socio_id');
    }

    /**
     * Nucleo familiare di appartenenza (f.20 — piano "Gestione 2").
     *
     * @return BelongsTo<Nucleo, $this>
     */
    public function nucleo(): BelongsTo
    {
        return $this->belongsTo(Nucleo::class, 'nucleo_id');
    }

    /** Dopo la riduzione dei dati la pulizia non ripassa: una nota nuova resterebbe per sempre. */
    public function accettaNote(): bool
    {
        return $this->dati_ridotti_il === null;
    }

    /**
     * Note interne degli admin sulla scheda socio (f.3 — piano "Gestione 2").
     * Nome distinto dalla colonna `note` (campo testo legacy).
     *
     * @return HasMany<NotaSocio, $this>
     */
    public function noteInterne(): HasMany
    {
        return $this->hasMany(NotaSocio::class, 'socio_id');
    }

    /**
     * Richieste di modifica dei dati anagrafici (f.19 — piano "Gestione 2").
     *
     * @return HasMany<RichiestaModificaDati, $this>
     */
    public function richiesteModificaDati(): HasMany
    {
        return $this->hasMany(RichiestaModificaDati::class, 'socio_id');
    }

    /**
     * Il socio è minorenne alla data indicata (default: oggi)? (f.22)
     * False se la data di nascita non è nota.
     */
    public function isMinorenne(\DateTimeInterface|string|null $allaData = null): bool
    {
        if ($this->data_nascita === null) {
            return false;
        }

        $riferimento = $allaData !== null
            ? Carbon::parse($allaData)
            : OraItaliana::oggi();

        return $this->data_nascita->diffInYears($riferimento) < 18;
    }

    /**
     * Il tutore è valorizzato (soci minorenni, f.22)?
     */
    public function hasTutore(): bool
    {
        return filled($this->tutore_nome);
    }

    /**
     * Ricerca full-text via Laravel Scout (driver database — miglioramento 14).
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'nome' => (string) $this->nome,
            'cognome' => (string) $this->cognome,
            'email' => (string) $this->email,
            'codice_fiscale' => (string) $this->codice_fiscale,
            'numero_socio' => (string) $this->numero_socio,
        ];
    }

    /**
     * Consensi espressi nei moduli pubblici (registro GDPR).
     *
     * @return HasMany<Consenso, $this>
     */
    public function consensi(): HasMany
    {
        return $this->hasMany(Consenso::class, 'socio_id');
    }

    public const COLLEZIONE_FOTO = 'foto';

    /**
     * Foto del socio (tessera): disco privato, servita solo da FotoSocioController.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE_FOTO)
            ->useDisk('media_private')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->singleFile();
    }

    /**
     * File locale della foto in formato tessera, null se assente. Non ci sono
     * conversioni: FotoSocioService salva già il JPEG 480 × 600 (4:5) senza
     * metadati (issue #48); le foto caricate prima si rielaborano con
     * `soci:rielabora-foto`.
     */
    public function fotoPercorso(): ?string
    {
        $media = $this->getFirstMedia(self::COLLEZIONE_FOTO);
        if ($media === null) {
            return null;
        }
        $path = $media->getPath();

        return is_file($path) ? $path : null;
    }

    /** Contenuto dell'archivio dei dati personali (spatie/laravel-personal-data-export). */
    public function selectPersonalData(PersonalDataSelection $personalDataSelection): void
    {
        app(ArchivioDatiPersonali::class)->riempi($personalDataSelection, $this);
    }

    public function personalDataExportName(): string
    {
        return 'dati-personali.zip';
    }
}
