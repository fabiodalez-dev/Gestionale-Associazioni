<?php

namespace App\Models;

use App\Contracts\AttivitaPagata;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prenotazione interna di uno spazio (f.8 del piano "Organizzazione 3"):
 * intervallo [dal, al] con rilevazione conflitti di overlap sullo stesso
 * spazio (scopeInConflittoCon).
 */
class PrenotazioneSpazio extends Model implements AttivitaPagata
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use NelPerimetroSedeTramite;

    /**
     * Il perimetro per sede passa dallo spazio prenotato: lo scope dello spazio
     * lascia visibili anche quelli di tutta l'associazione (sede vuota).
     */
    public const PERIMETRO_TRAMITE = 'spazio';

    public const STATO_CONFERMATA = 'confermata';

    /** Richiesta di un socio da valutare: l'orario è già occupato. */
    public const STATO_IN_APPROVAZIONE = 'in_approvazione';

    /** Non occupa più l'orario; resta finché la segreteria non la elimina. */
    public const STATO_ANNULLATA = 'annullata';

    /** Annullata dopo il pagamento, con il rimborso già fatto dalla segreteria. */
    public const STATO_RIMBORSATA = 'rimborsata';

    /** Stati che lasciano libero l'orario. */
    public const CHIUSI = [self::STATO_ANNULLATA, self::STATO_RIMBORSATA];

    /** @api etichette per le viste */
    public const STATI = [
        self::STATO_CONFERMATA => 'Confermata',
        self::STATO_IN_APPROVAZIONE => 'Da approvare',
        self::STATO_ANNULLATA => 'Annullata',
        self::STATO_RIMBORSATA => 'Annullata e rimborsata',
    ];

    protected $table = 'prenotazioni_spazi';

    /** @var array<string, mixed> */
    protected $attributes = [
        'stato' => self::STATO_CONFERMATA,
    ];

    protected $fillable = [
        'associazione_id',
        'spazio_id',
        'titolo',
        'dal',
        'al',
        'richiedente_id',
        'note',
        'socio_id',
        'stato',
        'importo',
        'quota_id',
        'paga_entro',
        'promemoria_at',
    ];

    protected function casts(): array
    {
        return [
            'dal' => 'datetime',
            'al' => 'datetime',
            'importo' => 'decimal:2',
            'paga_entro' => 'datetime',
            'promemoria_at' => 'datetime',
        ];
    }

    /**
     * Prenotazioni dello stesso spazio che si sovrappongono all'intervallo
     * indicato (overlap aperto: dal < al_altro AND al > dal_altro, f.8).
     *
     * @param  Builder<PrenotazioneSpazio>  $query
     * @return Builder<PrenotazioneSpazio>
     */
    public function scopeInConflittoCon(
        Builder $query,
        string $spazioId,
        \DateTimeInterface|string $dal,
        \DateTimeInterface|string $al,
        ?string $ignoraId = null
    ): Builder {
        return $query->occupanti()->where('spazio_id', $spazioId)
            ->where('dal', '<', $al)
            ->where('al', '>', $dal)
            ->when($ignoraId !== null, fn (Builder $q) => $q->whereKeyNot($ignoraId));
    }

    /** L'orario è suo: il termine per pagare non lo libera più. */
    public function quotaPagata(): void
    {
        if ($this->paga_entro !== null) {
            $this->forceFill(['paga_entro' => null])->save();
        }
    }

    public function nomeAttivita(): ?string
    {
        return in_array($this->stato, self::CHIUSI, true) ? null : 'la prenotazione di '.($this->spazio()->withoutGlobalScopes()->value('nome') ?? 'uno spazio').' del '.$this->quando();
    }

    /**
     * @return BelongsTo<Spazio, $this>
     */
    public function spazio(): BelongsTo
    {
        return $this->belongsTo(Spazio::class, 'spazio_id');
    }

    /**
     * Utente admin che ha richiesto la prenotazione.
     *
     * @return BelongsTo<Utente, $this>
     */
    public function richiedente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'richiedente_id');
    }

    /**
     * Quelle che occupano l'orario: tutte tranne le annullate.
     *
     * @param  Builder<PrenotazioneSpazio>  $query
     * @return Builder<PrenotazioneSpazio>
     */
    public function scopeOccupanti(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('stato'), self::CHIUSI);
    }

    /** Giorno e orario da leggere: 12/01/2027 18:00–19:00. */
    public function quando(): string
    {
        return $this->dal->format('d/m/Y H:i').'–'.$this->al->format($this->dal->isSameDay($this->al->copy()->subSecond()) ? 'H:i' : 'd/m/Y H:i');
    }

    /**
     * Annullata dopo il pagamento: la segreteria deve decidere il rimborso.
     *
     * @api usato nelle viste
     */
    public function daRimborsare(): bool
    {
        return $this->stato === self::STATO_ANNULLATA && $this->quota?->data_pagamento !== null;
    }

    /**
     * Socio che ha prenotato dall'area soci.
     *
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Quota, $this>
     */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class, 'quota_id');
    }
}
