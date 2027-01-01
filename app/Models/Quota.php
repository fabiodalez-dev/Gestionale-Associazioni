<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Services\Pagamenti\CodicePagamento;
use App\Services\Pagamenti\ConPagatore;
use App\Services\Pagamenti\Pagabile;
use App\Support\ModalitaAsdAttiva;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Quota extends Model implements Pagabile
{
    use BelongsToAssociazione;
    use ConPagatore;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_PAGATA = 'Pagata';

    public const STATO_DA_PAGARE = 'Da Pagare';

    public const STATO_SCADUTA = 'Scaduta';

    public const STATO_IN_SCADENZA = 'In Scadenza';

    public const STATO_ANNULLATA = 'Annullata';

    /**
     * Quota sociale: l'unica che emette la tessera, attiva il socio in
     * attesa di pagamento e conta per rinnovi, apertura anno, campagna
     * rinnovi, quote doppie e requisito delle assemblee. I solleciti
     * riguardano invece le quote di ogni categoria.
     */
    public const CATEGORIA_ASSOCIATIVA = 'associativa';

    /** Quote delle attività sportive (modalità ASD/SSD, issue #83). */
    public const CATEGORIA_CORSO = 'corso';

    public const CATEGORIA_CARNET = 'carnet';

    public const CATEGORIA_CENTRO_ESTIVO = 'centro_estivo';

    /** Uso di uno spazio prenotato dal socio. */
    public const CATEGORIA_SPAZIO = 'spazio';

    /** Tutto il resto che un socio deve pagare: una divisa, un contributo, un rimborso. */
    public const CATEGORIA_ALTRO = 'altro';

    /** @var array<string, string> */
    public const CATEGORIE = [
        self::CATEGORIA_ASSOCIATIVA => 'Quota associativa',
        self::CATEGORIA_CORSO => 'Corso',
        self::CATEGORIA_CARNET => 'Carnet',
        self::CATEGORIA_CENTRO_ESTIVO => 'Centro estivo',
        self::CATEGORIA_SPAZIO => 'Uso di uno spazio',
        self::CATEGORIA_ALTRO => 'Altro',
    ];

    /** Quelle che si scelgono creando una quota a mano: l'uso di uno spazio nasce dalla prenotazione. */
    public const CATEGORIE_A_MANO = [self::CATEGORIA_ASSOCIATIVA, self::CATEGORIA_CORSO, self::CATEGORIA_CARNET, self::CATEGORIA_CENTRO_ESTIVO, self::CATEGORIA_ALTRO];

    /** Le quote pagate restano nei conti della sede anche se il socio è nel cestino; quelle aperte: senzaCestinati(). */
    public const PERIMETRO_CON_CESTINO = true;

    /** Chi non è stato ammesso non deve niente; un socio cessato può avere ancora arretrati. */
    public const MESSAGGIO_NON_AMMESSO = 'questa persona non è stata ammessa: non le si può chiedere una quota.';

    protected $table = 'quote';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'anno',
        'importo',
        'data_scadenza',
        'data_pagamento',
        'stato',
        'tipo',
        'categoria',
        'riferimento_type',
        'riferimento_id',
        // Natura fiscale e aliquota IVA (modalità ASD, fase 6): vuote = istituzionale
        // e aliquota predefinita delle impostazioni fiscali
        'natura',
        'aliquota_iva',
        'note',
        'metodo_pagamento',
        'gateway',
        'gateway_transaction_id',
        'payment_token',
        'payment_token_expires',
        'importo_pieno',
        'riduzione_id',
        'riduzione_motivo',
        'riduzioni_automatiche',
        'preavviso_decadenza_il',
        'preavviso_decadenza_entro',
        'annullata_at',
    ];

    protected $hidden = [
        'payment_token',
    ];

    /**
     * Default in memoria allineato al default del database: una quota
     * creata senza categoria è associativa anche prima di essere riletta.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'categoria' => self::CATEGORIA_ASSOCIATIVA,
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'importo' => 'decimal:2',
            'importo_pieno' => 'decimal:2',
            'riduzioni_automatiche' => 'boolean',
            'aliquota_iva' => 'decimal:2',
            'data_scadenza' => 'date',
            'preavviso_decadenza_il' => 'date',
            'preavviso_decadenza_entro' => 'date',
            'data_pagamento' => 'date',
            'payment_token_expires' => 'datetime',
            'annullata_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Annullata = come se non ci fosse, dappertutto (totali, solleciti, SEPA,
        // rinnovi, pagamenti): chi la deve mostrare la chiede con conAnnullate()
        static::addGlobalScope('annullate', fn (Builder $query) => $query->whereNull($query->qualifyColumn('annullata_at')));
        static::creating(function (self $quota): void {
            $quota->codice_pagamento ??= app(CodicePagamento::class)->libero((string) $quota->associazione_id);
        });
        // La data di pagamento decide: la colonna `stato` la segue sempre,
        // anche per contanti, bonifici, addebiti SEPA e addebiti restituiti
        static::saving(function (self $quota): void {
            if ($quota->exists && ! $quota->isDirty(['data_pagamento', 'stato'])) {
                return;
            }
            if ($quota->isPagata()) {
                $quota->stato = self::STATO_PAGATA;
            } elseif (in_array($quota->getAttribute('stato'), [null, self::STATO_PAGATA], true)) {
                $quota->stato = self::STATO_DA_PAGARE;
            }
        });
        // Importo cambiato a mano: la riduzione non lo spiega più
        static::updating(function (self $quota): void {
            if ($quota->isDirty('importo') && ! $quota->isDirty(['importo_pieno', 'riduzione_id', 'riduzione_motivo'])) {
                $quota->fill(['importo_pieno' => null, 'riduzione_id' => null, 'riduzione_motivo' => null, 'riduzioni_automatiche' => false]);
            }
        });
    }

    /** Codice per la causale del bonifico; le quote nate prima della 0.8.0 lo ricevono qui. */
    public function codicePagamento(): string
    {
        if ($this->codice_pagamento === null) {
            // Solo se è ancora vuoto: due richieste insieme danno lo stesso codice
            self::query()->withoutGlobalScopes()->whereKey($this->id)->whereNull('codice_pagamento')->update(['codice_pagamento' => app(CodicePagamento::class)->libero((string) $this->associazione_id)]);
            $this->codice_pagamento = self::query()->withoutGlobalScopes()->whereKey($this->id)->value('codice_pagamento');
            $this->syncOriginalAttribute('codice_pagamento');
        }

        return (string) $this->codice_pagamento;
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * Ricevuta di pagamento emessa per la quota (f.21, una sola per quota).
     *
     * @return HasOne<Ricevuta, $this>
     */
    public function ricevuta(): HasOne
    {
        return $this->hasOne(Ricevuta::class, 'quota_id');
    }

    /**
     * Movimento di prima nota generato dal pagamento della quota
     * (f.13 — piano "Gestione 2", hook idempotente del modulo).
     *
     * @return MorphOne<Movimento, $this>
     */
    public function movimento(): MorphOne
    {
        return $this->morphOne(Movimento::class, 'origine');
    }

    /**
     * Iscrizione al corso o carnet che ha generato la quota (modalità ASD).
     *
     * @return MorphTo<Model, $this>
     */
    public function riferimento(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Solo le quote sociali (vedi CATEGORIA_ASSOCIATIVA).
     *
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function scopeAssociative(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('categoria'), self::CATEGORIA_ASSOCIATIVA);
    }

    /**
     * Anche le quote annullate, che di solito restano fuori.
     *
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function scopeConAnnullate(Builder $query): Builder
    {
        return $query->withoutGlobalScope('annullate');
    }

    /**
     * Senza le quote ancora da pagare dei soci nel cestino: nessuno le
     * incasserà, quindi non stanno in elenchi, totali e avvisi. Le pagate e le
     * annullate restano. Chi incassa per codice o per id le trova comunque.
     *
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function scopeSenzaCestinati(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull($q->qualifyColumn('data_pagamento'))
            ->orWhereNotNull($q->qualifyColumn('annullata_at'))
            ->orWhereHas('socio', fn (Builder $s) => $s->withoutGlobalScopes()->whereNull($s->qualifyColumn('deleted_at'))));
    }

    /**
     * Di ogni associazione e di ogni sede; le annullate restano fuori.
     *
     * @return Builder<Quota>
     */
    public static function ovunque(): Builder
    {
        return self::query()->withoutGlobalScopes(['associazione', 'sede']);
    }

    /**
     * Quote in uno stato, con le stesse regole di statoCalcolato(). Un valore
     * diverso (es. "Tutti") non filtra.
     *
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function scopeConStato(Builder $query, string $stato, int $giorniPreavviso = 30): Builder
    {
        $oggi = OraItaliana::oggi();
        $soglia = $oggi->copy()->addDays($giorniPreavviso);

        return match ($stato) {
            self::STATO_ANNULLATA => $query->withoutGlobalScope('annullate')->whereNotNull('annullata_at'),
            self::STATO_PAGATA => $query->whereNotNull('data_pagamento'),
            self::STATO_SCADUTA => $query->whereNull('data_pagamento')->whereDate('data_scadenza', '<', $oggi),
            self::STATO_IN_SCADENZA => $query->whereNull('data_pagamento')
                ->whereDate('data_scadenza', '>=', $oggi)->whereDate('data_scadenza', '<=', $soglia),
            self::STATO_DA_PAGARE => $query->whereNull('data_pagamento')->whereDate('data_scadenza', '>', $soglia),
            default => $query,
        };
    }

    /**
     * Quote di un minore pagate online dall'account quando ne era tutore: la
     * ricevuta resta sua anche a tutela finita. Se la quota passa a un socio
     * di cui non è mai stato tutore non vale più.
     *
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function scopePagateInTutelaDa(Builder $query, Account $account): Builder
    {
        return $query->where('quote.associazione_id', $account->associazione_id)
            ->where('quote.pagata_da_account_id', $account->id)
            ->whereNotNull('quote.data_pagamento')
            ->whereIn('quote.socio_id', Tutela::forAssociazione($account->associazione_id)
                ->where('account_id', $account->id)->select('socio_id'));
    }

    public function isAssociativa(): bool
    {
        return ($this->categoria ?? self::CATEGORIA_ASSOCIATIVA) === self::CATEGORIA_ASSOCIATIVA;
    }

    public function etichettaCategoria(): string
    {
        return self::CATEGORIE[$this->categoria] ?? (string) $this->categoria;
    }

    public function isPagata(): bool
    {
        return $this->data_pagamento !== null;
    }

    /** Da pagata ha già dato (o non dato) la tessera; se nasce da un'attività la categoria la decide quella. */
    public function categoriaModificabile(): bool
    {
        return ! $this->isPagata() && $this->riferimento_id === null;
    }

    public function isAnnullata(): bool
    {
        return $this->annullata_at !== null;
    }

    /**
     * Stato calcolato a runtime (la colonna `stato` sul DB è denormalizzata e inaffidabile):
     * Pagata se data_pagamento valorizzata; Scaduta se oltre data_scadenza;
     * In Scadenza entro $giorniPreavviso; altrimenti Da Pagare.
     */
    public function statoCalcolato(int $giorniPreavviso = 30): string
    {
        if ($this->isAnnullata()) {
            return self::STATO_ANNULLATA;
        }

        if ($this->isPagata()) {
            return self::STATO_PAGATA;
        }

        $oggi = OraItaliana::oggi();

        if ($this->data_scadenza->lt($oggi)) {
            return self::STATO_SCADUTA;
        }

        if ($this->data_scadenza->lte($oggi->copy()->addDays($giorniPreavviso))) {
            return self::STATO_IN_SCADENZA;
        }

        return self::STATO_DA_PAGARE;
    }

    public function hasValidPaymentToken(): bool
    {
        return $this->payment_token !== null
            && $this->payment_token_expires !== null
            && $this->payment_token_expires->isFuture()
            && ! $this->isPagata()
            && ! $this->isAnnullata();
    }

    // ------------------------------------------------------------------
    // Pagabile (checkout Stripe/PayPal)
    // ------------------------------------------------------------------

    public function getPagabileId(): string
    {
        return (string) $this->id;
    }

    public function getPagabileTipo(): string
    {
        return Pagabile::TIPO_QUOTA;
    }

    public function getAssociazioneId(): string
    {
        return (string) $this->associazione_id;
    }

    public function getImporto(): float
    {
        return (float) $this->importo;
    }

    /** Anno da mostrare: "2026", o "2026/2027" con l'anno sociale (issue #220). */
    public function annoScritto(): string
    {
        return ModalitaAsdAttiva::annoSociale($this->associazione_id)->scritto((int) $this->anno);
    }

    public function getDescrizioneRiga(): string
    {
        return ($this->associazione->nome ?? 'Associazione')
            .' - '.($this->tipo ?: 'Quota')
            ." Anno {$this->annoScritto()}";
    }

    public function getEmailPagatore(): ?string
    {
        $email = $this->socio()->withTrashed()->first()?->email;

        return filled($email) ? $email : null;
    }
}
