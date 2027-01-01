<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaCoordinate;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use App\Support\Media\ImmagineLocale;
use App\Support\Media\TracciaGpx;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property string|null $sede_id Sede dell'evento (colonna aggiunta in ciclo da add_sedi_perimetro, che larastan non legge)
 */
class Evento extends Model implements HasMedia
{
    use NelPerimetroSede;

    /** Sede vuota = di tutta l'associazione, visibile anche agli utenti limitati a una sede. */
    public const SEDE_FACOLTATIVA = true;

    use BelongsToAssociazione;
    use HaCoordinate;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use InteractsWithMedia;
    use SoftDeletes;

    public const STATO_BOZZA = 'bozza';

    public const STATO_PUBBLICATO = 'pubblicato';

    public const STATO_ARCHIVIATO = 'archiviato';

    public const STATI_PUBBLICAZIONE = [
        self::STATO_BOZZA,
        self::STATO_PUBBLICATO,
        self::STATO_ARCHIVIATO,
    ];

    /** Galleria foto dell'evento (f.24 — piano "Organizzazione 3"). */
    public const COLLEZIONE_GALLERIA = 'galleria';

    /** Immagine di copertina: sul disco pubblico, la mostra il sito */
    public const COLLEZIONE_COPERTINA = 'copertina';

    /** Numero massimo di foto nella galleria (f.24). */
    public const GALLERIA_MAX_FOTO = 20;

    /** PDF da leggere e tracce GPX da scaricare nella pagina dell'evento (#291, #324). */
    public const COLLEZIONE_DOCUMENTI = 'documenti';

    public const DOCUMENTI_MAX = 10;

    /** Voci della scheda dell'uscita, nell'ordine in cui si leggono (#424). */
    public const SCHEDA_USCITA = [
        'difficolta' => 'Difficoltà',
        'distanza_km' => 'Distanza',
        'dislivello_m' => 'Salita',
        'durata_ore' => 'Durata',
        'equipaggiamento' => 'Equipaggiamento',
        'accessibilita_motoria' => 'Accessibilità motoria',
        'accessibilita_sensoriale' => 'Accessibilità sensoriale',
        'trasporto_pubblico' => 'Arrivare con i mezzi pubblici',
    ];

    /**
     * Suggerimenti: la difficoltà resta un testo libero.
     *
     * @api letti dal modulo dell'evento
     */
    public const DIFFICOLTA_USCITA = [
        'T - Turistico',
        'E - Escursionistico',
        'EE - Escursionisti esperti',
        'EEA - Escursionisti esperti con attrezzatura',
        'EAI - Ambiente innevato',
        'Attività pratica leggera',
        'Attività pratica impegnativa',
    ];

    protected $table = 'eventi';

    /**
     * Default in-memory allineati ai default DB (modelli non ancora
     * ricaricati dal database, es. factory->create()).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'iscrizioni_aperte' => true,
        'richiede_approvazione' => false,
        'solo_soci' => false,
        'galleria_pubblica' => false,
    ];

    protected $fillable = [
        'associazione_id',
        'sede_id',
        'titolo',
        'descrizione',
        'data_evento',
        'data_fine',
        'luogo',
        'latitudine',
        'longitudine',
        'stato_pubblicazione',
        'capienza',
        'prezzo',
        'budget',
        'iscrizioni_dal',
        'iscrizioni_al',
        'iscrizioni_aperte',
        'richiede_approvazione',
        'max_posti_per_prenotazione',
        'lista_attesa_attiva',
        'annullamento_entro_ore',
        'immagine_url',
        'serie_id',
        'solo_soci',
        'spazio_id',
        'progetto_id',
        'galleria_pubblica',
        // Lezione di un corso (modalità ASD/SSD, issue #83) e suo istruttore (fase 4)
        'corso_id',
        'istruttore_id',
        // Acconto alla prenotazione, saldo entro N giorni prima dell'evento
        'acconto_percentuale',
        'saldo_giorni_prima',
        'acconto_rimborsabile',
        // Annullo e rinvio (PrenotazioneService): l'evento resta visibile con l'avviso
        'annullato_at',
        'rinviato_at',
        'rinviato_dal',
        'rinvio_entro',
        'avviso_cambio',
        // Modello dell'attestato di partecipazione
        'attestato',
        // Dati di chi partecipa e presa visione, chiesti alla prenotazione
        'dati_partecipanti',
        // Difficoltà, equipaggiamento e accessibilità delle uscite
        'scheda_uscita',
    ];

    /** Ciò che si vede su un calendario: se cambia, i calendari sostituiscono la voce. */
    private const CAMPI_CALENDARIO = ['titolo', 'data_evento', 'data_fine', 'luogo', 'latitudine', 'longitudine', 'annullato_at'];

    protected static function booted(): void
    {
        static::updating(function (self $evento): void {
            if ($evento->isDirty(self::CAMPI_CALENDARIO)) {
                $evento->revisione = (int) $evento->revisione + 1;
            }
        });
        // Con le tariffe il prezzo dell'evento è quello più basso: quello scritto
        // nel modulo resta da parte e torna quando le tariffe non ci sono più
        static::updating(function (self $evento): void {
            $prezzo = $evento->isDirty('prezzo') ? TariffaEvento::prezzoDa($evento->id) : null;
            if ($prezzo !== null && (float) $evento->prezzo !== $prezzo) {
                $evento->prezzo_senza_tariffe = $evento->prezzo;
                $evento->prezzo = $prezzo;
            }
        });
        // Un turno senza un luogo suo mostra quello dell'evento: anche la sua voce va sostituita
        static::updated(function (self $evento): void {
            if ($evento->wasChanged(['luogo', 'latitudine', 'longitudine', 'stato_pubblicazione'])) {
                Turno::query()->withoutGlobalScopes()->where('evento_id', $evento->id)->toBase()->increment('revisione');
            }
        });
        // Evento spostato a un altro giorno: i saldi da pagare seguono la nuova
        // data con la regola dell'evento, mai in un giorno passato
        static::updated(function (self $evento): void {
            $prima = $evento->getOriginal('data_evento');
            if (! $evento->wasChanged('data_evento') || $prima === null || $prima->isSameDay($evento->data_evento)) {
                return;
            }
            $entro = $evento->giornoSaldo()->max(OraItaliana::giorno());
            PagamentoPrenotazione::allTenants()->whereNull('pagato_at')->whereNotNull('entro')
                ->whereIn('prenotazione_id', Prenotazione::allTenants()->where('evento_id', $evento->id)->select('id'))->get()
                ->each(fn (PagamentoPrenotazione $saldo) => $saldo->forceFill(['entro' => $entro, 'sollecitato_il' => null])->save());
        });
    }

    protected function casts(): array
    {
        return [
            'data_evento' => 'datetime',
            'data_fine' => 'datetime',
            'latitudine' => 'decimal:6',
            'longitudine' => 'decimal:6',
            'capienza' => 'integer',
            'prezzo' => 'decimal:2',
            'prezzo_senza_tariffe' => 'decimal:2',
            'acconto_percentuale' => 'integer',
            'saldo_giorni_prima' => 'integer',
            'acconto_rimborsabile' => 'boolean',
            'budget' => 'decimal:2',
            'iscrizioni_dal' => 'datetime',
            'iscrizioni_al' => 'datetime',
            'iscrizioni_aperte' => 'boolean',
            'richiede_approvazione' => 'boolean',
            'max_posti_per_prenotazione' => 'integer',
            'lista_attesa_attiva' => 'boolean',
            'annullamento_entro_ore' => 'integer',
            'solo_soci' => 'boolean',
            'galleria_pubblica' => 'boolean',
            'annullato_at' => 'datetime',
            'rinviato_at' => 'datetime',
            'rinviato_dal' => 'datetime',
            'rinvio_entro' => 'date',
            'revisione' => 'integer',
            'attestato' => 'array',
            'dati_partecipanti' => 'array',
            'scheda_uscita' => 'array',
            'telegram_inviato_at' => 'datetime',
        ];
    }

    /**
     * Che cosa chiede l'evento a chi prenota (#291).
     *
     * @return array{raccogli: bool, codice_fiscale: bool, data_nascita: bool, contatto_emergenza: bool, telefono: bool, presa_visione: string, documento_id: int|null}
     */
    public function datiPartecipanti(): array
    {
        $scelte = is_array($this->dati_partecipanti) ? $this->dati_partecipanti : [];
        $raccogli = (bool) ($scelte['raccogli'] ?? false);

        return [
            'raccogli' => $raccogli,
            'codice_fiscale' => $raccogli && ($scelte['codice_fiscale'] ?? false),
            'data_nascita' => $raccogli && ($scelte['data_nascita'] ?? false),
            'contatto_emergenza' => $raccogli && ($scelte['contatto_emergenza'] ?? false),
            'telefono' => (bool) ($scelte['telefono'] ?? false),
            'presa_visione' => trim((string) ($scelte['presa_visione'] ?? '')),
            'documento_id' => isset($scelte['documento_id']) ? (int) $scelte['documento_id'] : null,
        ];
    }

    /**
     * Le voci scritte nella scheda dell'uscita, con i numeri come numeri; null se non ce n'è nessuna.
     *
     * @return non-empty-array<string, string|int|float>|null
     */
    public function schedaUscita(): ?array
    {
        $scritte = is_array($this->scheda_uscita) ? $this->scheda_uscita : [];
        $scheda = [];
        foreach (array_keys(self::SCHEDA_USCITA) as $campo) {
            $voce = $scritte[$campo] ?? null;
            if (is_scalar($voce) && filled($voce)) {
                $scheda[$campo] = match ($campo) {
                    'distanza_km', 'durata_ore' => (float) $voce,
                    'dislivello_m' => (int) $voce,
                    default => (string) $voce,
                };
            }
        }

        return $scheda === [] ? null : $scheda;
    }

    /**
     * MySQL riordina le chiavi del JSON: le stesse voci in un altro ordine non
     * sono una modifica.
     *
     * @param  array<string, mixed>|null  $scheda
     */
    public function setSchedaUscitaAttribute(?array $scheda): void
    {
        $prima = $this->scheda_uscita;
        $dopo = $scheda;
        if (is_array($prima) && is_array($dopo)) {
            ksort($prima);
            ksort($dopo);
            if ($prima === $dopo) {
                return;
            }
        }
        $this->attributes['scheda_uscita'] = $scheda === null ? null : $this->castAttributeAsJson('scheda_uscita', $scheda);
    }

    /**
     * La scheda dell'uscita da leggere: etichetta e testo, nella lingua della pagina.
     *
     * @return array<string, string>
     */
    public function vociSchedaUscita(): array
    {
        $voci = [];
        foreach ($this->schedaUscita() ?? [] as $campo => $voce) {
            $voci[(string) __(self::SCHEDA_USCITA[$campo])] = match ($campo) {
                'distanza_km' => str_replace('.', ',', (string) $voce).' km',
                'dislivello_m' => $voce.' m',
                'durata_ore' => (float) $voce === 1.0 ? (string) __('1 ora') : (string) __(':ore ore', ['ore' => str_replace('.', ',', (string) $voce)]),
                default => (string) $voce,
            };
        }

        return $voci;
    }

    /** Prima di prenotare c'è la pagina dei dati di chi partecipa o delle condizioni da accettare? */
    public function chiedeDati(): bool
    {
        $chiede = $this->datiPartecipanti();

        return $chiede['raccogli'] || $chiede['telefono'] || $chiede['presa_visione'] !== '';
    }

    /** Il PDF da leggere prima di confermare la presa visione. */
    public function regolamento(): ?Media
    {
        $id = $this->datiPartecipanti()['documento_id'];

        return $id === null ? null : $this->getMedia(self::COLLEZIONE_DOCUMENTI)->firstWhere('id', $id);
    }

    /** Annullato, ma ancora visibile con l'avviso (diverso dall'evento nel cestino). */
    public function isAnnullato(): bool
    {
        return $this->annullato_at !== null;
    }

    /** Spostato a una nuova data che deve ancora arrivare. */
    public function isRinviato(): bool
    {
        return ! $this->isAnnullato() && $this->rinviato_at !== null && $this->data_evento->gt(OraItaliana::adesso());
    }

    /** Chi aveva prenotato può ancora confermare la nuova data o rinunciare. */
    public function rinvioAperto(): bool
    {
        return $this->isRinviato() && $this->rinvio_entro !== null && $this->rinvio_entro->copy()->endOfDay()->gt(OraItaliana::adesso());
    }

    /**
     * Eventi che si fanno: gli annullati restano sul sito ma non contano
     * fra quelli in programma o svolti.
     *
     * @param  Builder<Evento>  $query
     * @return Builder<Evento>
     */
    public function scopeNonAnnullati(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('annullato_at'));
    }

    /**
     * Corso di cui l'evento è una lezione (modalità ASD/SSD, issue #83).
     *
     * @return BelongsTo<Corso, $this>
     */
    public function corso(): BelongsTo
    {
        return $this->belongsTo(Corso::class, 'corso_id');
    }

    /**
     * Istruttore della lezione (modalità ASD/SSD, fase 4); vuoto = tutti
     * gli istruttori assegnati al corso.
     *
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }

    /** L'evento è la lezione di un corso? */
    public function isLezione(): bool
    {
        return $this->corso_id !== null;
    }

    /**
     * L'evento fa parte di una serie ricorrente (f.8)?
     */
    public function isInSerie(): bool
    {
        return $this->serie_id !== null;
    }

    /**
     * Evento riservato ai soci attivi (f.10)?
     */
    public function isRiservatoAiSoci(): bool
    {
        return (bool) $this->solo_soci;
    }

    /**
     * Le altre occorrenze della stessa serie ricorrente (f.8).
     *
     * @param  Builder<Evento>  $query
     * @return Builder<Evento>
     */
    public function scopeDellaSerie(Builder $query, string $serieId): Builder
    {
        return $query->where('serie_id', $serieId);
    }

    /**
     * Solo eventi visibili sul frontend pubblico.
     *
     * @param  Builder<Evento>  $query
     * @return Builder<Evento>
     */
    public function scopePubblicati(Builder $query): Builder
    {
        return $query->where('stato_pubblicazione', self::STATO_PUBBLICATO);
    }

    /**
     * Eventi pubblicati aperti a tutti (esclusi i riservati ai soci): sono
     * quelli da esporre fuori dal mini-sito (sitemap, feed RSS, llms.txt).
     *
     * @param  Builder<Evento>  $query
     * @return Builder<Evento>
     */
    public function scopePubblici(Builder $query): Builder
    {
        return $query->pubblicati()->where($query->qualifyColumn('solo_soci'), false);
    }

    /**
     * Somma dei posti delle prenotazioni attive in `posti_occupati`, letta da
     * postiDisponibili() al posto di una query per evento.
     */
    public function scopeConPostiOccupati(Builder $query): Builder
    {
        return $query->withSum(['prenotazioni as posti_occupati' => fn (Builder $q) => $q
            ->withoutGlobalScope('associazione')
            ->whereIn('stato', Prenotazione::STATI_ATTIVI)], 'posti');
    }

    /**
     * Solo eventi con almeno un posto libero (capienza null = illimitata),
     * con lo stesso conteggio di Prenotazione::postiOccupati().
     */
    public function scopeConPostiLiberi(Builder $query): Builder
    {
        $occupati = Prenotazione::query()
            ->withoutGlobalScope('associazione')
            ->selectRaw('COALESCE(SUM(posti), 0)')
            ->whereColumn('prenotazioni.evento_id', 'eventi.id')
            ->whereIn('stato', Prenotazione::STATI_ATTIVI);

        return $query->where(fn (Builder $w) => $w
            ->whereNull('capienza')
            ->orWhere('capienza', '>', $occupati));
    }

    /**
     * Posti ancora disponibili (null = capienza illimitata).
     *
     * SOLA LETTURA (liste, dettaglio evento): per decidere se accettare una
     * prenotazione il conteggio va rifatto dentro DB::transaction con
     * lockForUpdate() sulla riga eventi (vedi PrenotazioneService).
     */
    public function postiDisponibili(): ?int
    {
        if ($this->capienza === null) {
            return null;
        }

        // Elenchi: posti già sommati in query con scopeConPostiOccupati (niente N+1)
        $occupati = array_key_exists('posti_occupati', $this->attributes)
            ? (int) $this->attributes['posti_occupati']
            : Prenotazione::postiOccupati($this->id);

        return max(0, $this->capienza - $occupati);
    }

    /**
     * L'evento accetta prenotazioni dal frontend pubblico?
     * (Pubblicato, non ancora iniziato, iscrizioni non chiuse manualmente,
     * finestra iscrizioni aperta.)
     */
    public function isPrenotabile(): bool
    {
        if ($this->isAnnullato()) {
            return false;
        }

        if ($this->stato_pubblicazione !== self::STATO_PUBBLICATO) {
            return false;
        }

        if ($this->data_evento->lt(OraItaliana::adesso())) {
            return false;
        }

        if (! $this->iscrizioni_aperte) {
            return false;
        }

        if ($this->iscrizioni_dal !== null && $this->iscrizioni_dal->gt(OraItaliana::adesso())) {
            return false;
        }

        if ($this->iscrizioni_al !== null && $this->iscrizioni_al->lt(OraItaliana::adesso())) {
            return false;
        }

        return true;
    }

    /** La segreteria prenota per un socio anche a iscrizioni chiuse, ma non per un evento annullato, passato o in bozza. */
    public function accettaDallaSegreteria(): bool
    {
        return ! $this->isAnnullato() && $this->stato_pubblicazione === self::STATO_PUBBLICATO && $this->data_evento->gt(OraItaliana::adesso());
    }

    /**
     * Data entro cui versare il saldo per chi prenota oggi. Null se l'evento
     * non chiede l'acconto o se la data è già arrivata: allora si paga tutto.
     */
    public function saldoEntro(): ?CarbonInterface
    {
        if ($this->acconto_percentuale === null) {
            return null;
        }
        $entro = $this->giornoSaldo();

        return $entro->gt(OraItaliana::giorno()) ? $entro : null;
    }

    private function giornoSaldo(): CarbonInterface
    {
        return $this->data_evento->copy()->startOfDay()->subDays((int) $this->saldo_giorni_prima);
    }

    /** @return HasMany<TariffaEvento, $this> */
    public function tariffe(): HasMany
    {
        return $this->hasMany(TariffaEvento::class, 'evento_id');
    }

    public function isAPagamento(): bool
    {
        return (float) $this->prezzo > 0;
    }

    /**
     * @return HasMany<Prenotazione, $this>
     */
    public function prenotazioni(): HasMany
    {
        return $this->hasMany(Prenotazione::class, 'evento_id');
    }

    /**
     * @return HasMany<EventoPartecipante, $this>
     */
    public function partecipanti(): HasMany
    {
        return $this->hasMany(EventoPartecipante::class, 'evento_id');
    }

    /**
     * @return BelongsToMany<Socio, $this>
     */
    public function soci(): BelongsToMany
    {
        return $this->belongsToMany(Socio::class, 'eventi_partecipanti', 'evento_id', 'socio_id')
            ->withPivot(['stato_partecipazione', 'data_conferma', 'note']);
    }

    /**
     * @return HasMany<Tessera, $this>
     */
    public function tessereCreate(): HasMany
    {
        return $this->hasMany(Tessera::class, 'evento_creazione_id');
    }

    /**
     * Feedback post-evento dei partecipanti (f.11).
     *
     * @return HasMany<FeedbackEvento, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(FeedbackEvento::class, 'evento_id');
    }

    /**
     * Verbali collegati all'evento (es. assemblea, f.17).
     *
     * @return HasMany<Verbale, $this>
     */
    public function verbali(): HasMany
    {
        return $this->hasMany(Verbale::class, 'evento_id');
    }

    /**
     * Spese dell'evento (f.17 — piano "Gestione 2"): confrontate con
     * budget e incassi delle prenotazioni pagate.
     *
     * @return HasMany<SpesaEvento, $this>
     */
    public function spese(): HasMany
    {
        return $this->hasMany(SpesaEvento::class, 'evento_id');
    }

    /**
     * Spazio in cui si svolge l'evento (f.11 — piano "Organizzazione 3").
     *
     * @return BelongsTo<Spazio, $this>
     */
    public function spazio(): BelongsTo
    {
        return $this->belongsTo(Spazio::class, 'spazio_id');
    }

    /**
     * Progetto a cui l'evento contribuisce (f.14 — piano "Organizzazione 3").
     *
     * @return BelongsTo<Progetto, $this>
     */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /**
     * Turni di volontariato collegati all'evento (f.3 — piano "Organizzazione 3").
     *
     * @return HasMany<Turno, $this>
     */
    public function turni(): HasMany
    {
        return $this->hasMany(Turno::class, 'evento_id');
    }

    /**
     * Galleria foto dell'evento (f.24): max GALLERIA_MAX_FOTO immagini su
     * disco PRIVATO (media_private), fuori da public/. I file NON sono serviti
     * staticamente: sono raggiungibili solo via route autorizzata
     * (GalleriaEventoController::servi / serviPubblico) che verifica l'auth
     * admin o il flag galleria_pubblica. Disattivare/occultare la galleria
     * rende quindi effettivamente non scaricabili le foto (privacy/GDPR).
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE_COPERTINA)
            ->useDisk('public')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->singleFile();
        $this->addMediaCollection(self::COLLEZIONE_GALLERIA)
            ->useDisk('media_private')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->onlyKeepLatest(self::GALLERIA_MAX_FOTO);
        // Stesso disco privato: li serve solo DocumentiEventoController
        $this->addMediaCollection(self::COLLEZIONE_DOCUMENTI)->useDisk('media_private')->acceptsMimeTypes(['application/pdf', ...TracciaGpx::MIME]);
    }

    /**
     * Indirizzo dell'immagine di copertina, null se non c'è. Un indirizzo di
     * un altro sito, scritto prima della 0.24.1, non si usa: quel sito
     * saprebbe chi visita la pagina.
     */
    public function copertina(): ?string
    {
        $media = $this->getFirstMedia(self::COLLEZIONE_COPERTINA);
        if ($media !== null) {
            return $media->getFullUrl();
        }
        $indirizzo = trim((string) $this->immagine_url);

        return $indirizzo !== '' && ImmagineLocale::e($indirizzo) ? url($indirizzo) : null;
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->performOnCollections(self::COLLEZIONE_GALLERIA)
            ->nonQueued()
            ->width(400);
    }
}
