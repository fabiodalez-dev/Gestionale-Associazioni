<?php

namespace App\Models;

use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Struttura\LogoAssociazione;
use App\Settings\AsdFiscoSettings;
use App\Settings\AsdSettings;
use App\Settings\CorsiSettings;
use App\Settings\DonazioniSettings;
use App\Settings\FatturazioneSettings;
use App\Settings\ImpostazioniAssociazione;
use App\Settings\IscrizioniSettings;
use App\Settings\ModuliSettings;
use App\Settings\SepaSettings;
use App\Settings\TesseramentoSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Associazione extends Model implements HasMedia
{
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use InteractsWithMedia;

    /** Iscrizione socio: l'admin approva la richiesta (Socio "In Attesa"). */
    public const MODALITA_PREISCRIZIONE = 'preiscrizione';

    /** Iscrizione socio: Socio "Attivo" e account collegato subito. */
    public const MODALITA_DIRETTA = 'diretta';

    public const MODALITA_ISCRIZIONE = [
        self::MODALITA_PREISCRIZIONE,
        self::MODALITA_DIRETTA,
    ];

    /**
     * Step di default (giorni prima della scadenza tessera) dei promemoria
     * rinnovo multi-step (f.3), usati se promemoria_rinnovo_config è NULL.
     */
    public const PROMEMORIA_RINNOVO_DEFAULT = [30, 15, 3];

    protected $table = 'associazioni';

    /** @var array<class-string<ImpostazioniAssociazione>, ImpostazioniAssociazione> */
    private array $impostazioniCaricate = [];

    /**
     * Default in-memory allineati ai default DB (modelli non ancora
     * ricaricati dal database, es. factory->create()).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'iscrizioni_socio_aperte' => true,
        'modalita_iscrizione' => self::MODALITA_PREISCRIZIONE,
    ];

    protected $fillable = [
        'nome',
        'slug',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'citta',
        'provincia',
        'cap',
        'email',
        'telefono',
        'costo_tessera',
        'logo_url',
        'attiva',
        'frontend_pubblico_attivo',
        'descrizione_pubblica',
        'tipo_scadenza_default',
        'giorni_notifica_scadenza',
        'template_email_scadenza',
        'privacy_policy_html',
        'campi_obbligatori_config',
        'iscrizioni_socio_aperte',
        'modalita_iscrizione',
        'iscrizione_form_config',
        'promemoria_rinnovo_config',
        'auguri_automatici',
    ];

    protected function casts(): array
    {
        return [
            'attiva' => 'boolean',
            'frontend_pubblico_attivo' => 'boolean',
            'costo_tessera' => 'decimal:2',
            'giorni_notifica_scadenza' => 'integer',
            'campi_obbligatori_config' => 'array',
            'iscrizioni_socio_aperte' => 'boolean',
            'iscrizione_form_config' => 'array',
            'promemoria_rinnovo_config' => 'array',
            'auguri_automatici' => 'boolean',
        ];
    }

    /**
     * Impostazioni dell'associazione (spatie/laravel-settings, una istanza per
     * modello): $associazione->impostazioni(TesseramentoSettings::class).
     *
     * @template T of ImpostazioniAssociazione
     *
     * @param  class-string<T>  $classe
     * @return T
     */
    public function impostazioni(string $classe): ImpostazioniAssociazione
    {
        return $this->impostazioniCaricate[$classe] ??= $classe::per($this);
    }

    public function tesseramento(): TesseramentoSettings
    {
        return $this->impostazioni(TesseramentoSettings::class);
    }

    public function iscrizioni(): IscrizioniSettings
    {
        return $this->impostazioni(IscrizioniSettings::class);
    }

    public function moduli(): ModuliSettings
    {
        return $this->impostazioni(ModuliSettings::class);
    }

    /** Modalità ASD/SSD (issue #83). */
    public function asd(): AsdSettings
    {
        return $this->impostazioni(AsdSettings::class);
    }

    /**
     * Impostazioni di corsi e carnet, null se i corsi sono spenti: accesi con
     * la modalità ASD/SSD oppure da soli (CorsiSettings).
     */
    public function corsi(): ?AsdSettings
    {
        return $this->asd()->attiva || $this->impostazioni(CorsiSettings::class)->attivi ? $this->asd() : null;
    }

    /** Impostazioni fiscali della modalità ASD/SSD (issue #83, fase 6). */
    public function asdFisco(): AsdFiscoSettings
    {
        return $this->impostazioni(AsdFiscoSettings::class);
    }

    public function fatturazione(): FatturazioneSettings
    {
        return $this->impostazioni(FatturazioneSettings::class);
    }

    public function sepa(): SepaSettings
    {
        return $this->impostazioni(SepaSettings::class);
    }

    public function datiDonazioni(): DonazioniSettings
    {
        return $this->impostazioni(DonazioniSettings::class);
    }

    /**
     * Lo scorporo dell'IVA si applica solo con la modalità ASD attiva, la
     * partita IVA dell'associazione e l'IVA attivata nelle impostazioni fiscali.
     */
    public function ivaApplicabile(): bool
    {
        return $this->asd()->attiva && filled($this->partita_iva) && $this->asdFisco()->iva_attiva;
    }

    /**
     * Il tipo scadenza "stagione" si può scegliere (e conservare): con la
     * modalità ASD accesa, oppure se è già salvato. Spegnendo la modalità la
     * scelta resta, così riaccendendola torna la stagione; finché è spenta
     * AnnoSociale usa comunque l'anno solare.
     */
    public function stagioneSceglibile(): bool
    {
        return $this->asd()->attiva
            || $this->tesseramento()->tipo_scadenza_default === Tessera::TIPO_SCADENZA_STAGIONE;
    }

    /** Usato da ImpostazioniAssociazione::save() perché il modello veda i valori salvati. */
    public function ricordaImpostazioni(ImpostazioniAssociazione $impostazioni): void
    {
        $this->impostazioniCaricate[$impostazioni::class] = $impostazioni;
    }

    public function refresh()
    {
        $this->impostazioniCaricate = [];

        return parent::refresh();
    }

    /**
     * Logo (LogoAssociazione): pubblico perché serve a pagine pubbliche ed email.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(LogoAssociazione::COLLEZIONE)
            ->useDisk('public')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('miniatura')
            ->performOnCollections(LogoAssociazione::COLLEZIONE)
            ->nonQueued()
            ->fit(Fit::Contain, 400, 400);

        $this->addMediaConversion('email')
            ->performOnCollections(LogoAssociazione::COLLEZIONE)
            ->nonQueued()
            ->fit(Fit::Contain, 300, 100);
    }

    /** URL assoluto del logo, null se assente. */
    public function logoUrl(string $conversione = ''): ?string
    {
        return app(LogoAssociazione::class)->url($this, $conversione);
    }

    /**
     * Step promemoria rinnovo del tenant (giorni prima della scadenza,
     * ordinati decrescenti); default PROMEMORIA_RINNOVO_DEFAULT.
     *
     * @return list<int>
     */
    public function promemoriaRinnovoSteps(): array
    {
        return $this->tesseramento()->promemoriaRinnovoSteps();
    }

    public function isIscrizioneDiretta(): bool
    {
        return $this->iscrizioni()->diretta();
    }

    protected static function booted(): void
    {
        // Slug auto-generato dal nome alla creazione (stesso algoritmo del
        // backfill in migration: Str::slug + suffisso numerico su collisione)
        static::creating(function (self $associazione) {
            if (blank($associazione->slug) && filled($associazione->nome)) {
                $associazione->slug = static::generaSlugUnivoco($associazione->nome);
            }
        });

        // I dati figli vanno via per cascade FK, senza eventi Eloquent: le
        // immagini allegate alle discussioni del tenant si tolgono qui
        static::deleted(function (self $associazione): void {
            // Solo dopo il commit: con un rollback i file devono restare
            DB::afterCommit(fn () => Storage::disk(DiscussioneMessaggio::DISCO_ALLEGATI)->deleteDirectory(DiscussioneMessaggio::cartellaTenant($associazione->id)));
            // Firme e certificati parcheggiati dai moduli pubblici: le righe
            // spariscono col cascade della FK, senza il callback del modello
            DB::afterCommit(fn () => Storage::disk('local')->deleteDirectory(IscrizioneDaConfermare::CARTELLA_ALLEGATI.'/'.$associazione->id));
        });
    }

    /**
     * Tag con cui il super admin raggruppa le associazioni; quelli dei soci sono tags().
     *
     * @return BelongsToMany<TagAssociazione, $this>
     */
    public function tagAssociazione(): BelongsToMany
    {
        return $this->belongsToMany(TagAssociazione::class, 'associazione_tag', 'associazione_id', 'tag_associazione_id')->orderBy('nome');
    }

    /**
     * Associazioni con il mini-sito pubblico raggiungibile: attive e con il
     * frontend pubblico acceso (sitemap, llms.txt, RisolviTenantPubblico).
     *
     * @param  Builder<Associazione>  $query
     * @return Builder<Associazione>
     */
    public function scopeVisibiliPubblicamente(Builder $query): Builder
    {
        return $query->where('attiva', true)->where('frontend_pubblico_attivo', true);
    }

    /** Il mini-sito pubblico è raggiungibile? (vedi scopeVisibiliPubblicamente) */
    public function isVisibilePubblicamente(): bool
    {
        return (bool) $this->attiva && (bool) $this->frontend_pubblico_attivo;
    }

    /**
     * Slug univoco a partire dal nome (suffisso -2, -3, ... su collisione).
     */
    public static function generaSlugUnivoco(string $nome): string
    {
        $base = Str::slug(Str::limit($nome, 90, ''));

        if ($base === '') {
            $base = 'associazione';
        }

        $slug = $base;
        $i = 2;

        while (static::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }

    /**
     * @return HasMany<Utente, $this>
     */
    public function utenti(): HasMany
    {
        return $this->hasMany(Utente::class, 'associazione_id');
    }

    /**
     * @return HasMany<Socio, $this>
     */
    public function soci(): HasMany
    {
        return $this->hasMany(Socio::class, 'associazione_id');
    }

    /**
     * @return HasMany<Sede, $this>
     */
    public function sedi(): HasMany
    {
        return $this->hasMany(Sede::class, 'associazione_id');
    }

    /**
     * @return HasMany<TipoSocio, $this>
     */
    public function tipiSocio(): HasMany
    {
        return $this->hasMany(TipoSocio::class, 'associazione_id');
    }

    /**
     * @return HasMany<CategoriaSocio, $this>
     */
    public function categorieSocio(): HasMany
    {
        return $this->hasMany(CategoriaSocio::class, 'associazione_id');
    }

    /**
     * @return HasMany<Tessera, $this>
     */
    public function tessere(): HasMany
    {
        return $this->hasMany(Tessera::class, 'associazione_id');
    }

    /**
     * @return HasMany<TesseraTemplate, $this>
     */
    public function tesseraTemplates(): HasMany
    {
        return $this->hasMany(TesseraTemplate::class, 'associazione_id');
    }

    /**
     * @return HasMany<Quota, $this>
     */
    public function quote(): HasMany
    {
        return $this->hasMany(Quota::class, 'associazione_id');
    }

    /**
     * @return HasMany<Evento, $this>
     */
    public function eventi(): HasMany
    {
        return $this->hasMany(Evento::class, 'associazione_id');
    }

    /**
     * @return HasMany<Documento, $this>
     */
    public function documenti(): HasMany
    {
        return $this->hasMany(Documento::class, 'associazione_id');
    }

    /**
     * @return HasMany<DocumentoSocio, $this>
     */
    public function documentiSocio(): HasMany
    {
        return $this->hasMany(DocumentoSocio::class, 'associazione_id');
    }

    /**
     * @return HasMany<CampoPersonalizzato, $this>
     */
    public function campiPersonalizzati(): HasMany
    {
        return $this->hasMany(CampoPersonalizzato::class, 'associazione_id');
    }

    /**
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class, 'associazione_id');
    }

    /**
     * @return HasMany<GruppoDinamico, $this>
     */
    public function gruppiDinamici(): HasMany
    {
        return $this->hasMany(GruppoDinamico::class, 'associazione_id');
    }

    /**
     * @return HasMany<SavedFilter, $this>
     */
    public function savedFilters(): HasMany
    {
        return $this->hasMany(SavedFilter::class, 'associazione_id');
    }

    /**
     * @return HasMany<Verbale, $this>
     */
    public function verbali(): HasMany
    {
        return $this->hasMany(Verbale::class, 'associazione_id');
    }

    /**
     * @return HasMany<Scadenza, $this>
     */
    public function scadenze(): HasMany
    {
        return $this->hasMany(Scadenza::class, 'associazione_id');
    }

    /**
     * @return HasOne<SmtpSetting, $this>
     */
    public function smtpSetting(): HasOne
    {
        return $this->hasOne(SmtpSetting::class, 'associazione_id');
    }

    /**
     * @return HasOne<PaymentGatewaySetting, $this>
     */
    public function paymentGatewaySetting(): HasOne
    {
        return $this->hasOne(PaymentGatewaySetting::class, 'associazione_id');
    }

    /**
     * @return HasMany<EmailTemplate, $this>
     */
    public function emailTemplates(): HasMany
    {
        return $this->hasMany(EmailTemplate::class, 'associazione_id');
    }

    /**
     * @return HasMany<EmailQueue, $this>
     */
    public function emailQueue(): HasMany
    {
        return $this->hasMany(EmailQueue::class, 'associazione_id');
    }

    /**
     * @return HasMany<EmailLog, $this>
     */
    public function emailLogs(): HasMany
    {
        return $this->hasMany(EmailLog::class, 'associazione_id');
    }

    /**
     * @return HasMany<ApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'associazione_id');
    }

    /**
     * @return HasMany<StoricoAttivitaSocio, $this>
     */
    public function storicoAttivitaSoci(): HasMany
    {
        return $this->hasMany(StoricoAttivitaSocio::class, 'associazione_id');
    }

    /**
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class, 'associazione_id');
    }

    /**
     * @return HasMany<Prenotazione, $this>
     */
    public function prenotazioni(): HasMany
    {
        return $this->hasMany(Prenotazione::class, 'associazione_id');
    }

    /**
     * @return HasMany<RichiestaIscrizione, $this>
     */
    public function richiesteIscrizione(): HasMany
    {
        return $this->hasMany(RichiestaIscrizione::class, 'associazione_id');
    }

    /**
     * @return HasMany<PromemoriaInviato, $this>
     */
    public function promemoriaInviati(): HasMany
    {
        return $this->hasMany(PromemoriaInviato::class, 'associazione_id');
    }

    /**
     * @return HasMany<FeedbackEvento, $this>
     */
    public function feedbackEventi(): HasMany
    {
        return $this->hasMany(FeedbackEvento::class, 'associazione_id');
    }

    /**
     * @return HasMany<Cessazione, $this>
     */
    public function cessazioni(): HasMany
    {
        return $this->hasMany(Cessazione::class, 'associazione_id');
    }

    /**
     * @return HasMany<Carica, $this>
     */
    public function cariche(): HasMany
    {
        return $this->hasMany(Carica::class, 'associazione_id');
    }

    /**
     * @return HasMany<Ricevuta, $this>
     */
    public function ricevute(): HasMany
    {
        return $this->hasMany(Ricevuta::class, 'associazione_id');
    }

    /**
     * @return HasMany<NotaSocio, $this>
     */
    public function noteSocio(): HasMany
    {
        return $this->hasMany(NotaSocio::class, 'associazione_id');
    }

    /**
     * @return HasMany<AttivitaAdmin, $this>
     */
    public function attivitaAdmin(): HasMany
    {
        return $this->hasMany(AttivitaAdmin::class, 'associazione_id');
    }

    /**
     * @return HasMany<Annuncio, $this>
     */
    public function annunci(): HasMany
    {
        return $this->hasMany(Annuncio::class, 'associazione_id');
    }

    /**
     * @return HasMany<NewsletterInviata, $this>
     */
    public function newsletterInviate(): HasMany
    {
        return $this->hasMany(NewsletterInviata::class, 'associazione_id');
    }

    /**
     * @return HasMany<Sondaggio, $this>
     */
    public function sondaggi(): HasMany
    {
        return $this->hasMany(Sondaggio::class, 'associazione_id');
    }

    /**
     * @return HasMany<CategoriaMovimento, $this>
     */
    public function categorieMovimento(): HasMany
    {
        return $this->hasMany(CategoriaMovimento::class, 'associazione_id');
    }

    /**
     * @return HasMany<Movimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(Movimento::class, 'associazione_id');
    }

    /**
     * @return HasMany<Donazione, $this>
     */
    public function donazioni(): HasMany
    {
        return $this->hasMany(Donazione::class, 'associazione_id');
    }

    /**
     * @return HasMany<SpesaEvento, $this>
     */
    public function speseEvento(): HasMany
    {
        return $this->hasMany(SpesaEvento::class, 'associazione_id');
    }

    /**
     * @return HasMany<RichiestaModificaDati, $this>
     */
    public function richiesteModificaDati(): HasMany
    {
        return $this->hasMany(RichiestaModificaDati::class, 'associazione_id');
    }

    /**
     * @return HasMany<Nucleo, $this>
     */
    public function nuclei(): HasMany
    {
        return $this->hasMany(Nucleo::class, 'associazione_id');
    }

    /**
     * @return HasMany<Accesso, $this>
     */
    public function accessi(): HasMany
    {
        return $this->hasMany(Accesso::class, 'associazione_id');
    }
}
