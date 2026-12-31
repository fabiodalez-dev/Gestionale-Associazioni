<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;

class Verbale extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;
    use SoftDeletes;

    public const TIPI_RIUNIONE = [
        'Assemblea Ordinaria',
        'Assemblea Straordinaria',
        'Consiglio Direttivo',
        'Commissione',
    ];

    /** I soli verbali che si possono mostrare a tutti i soci. */
    public const ASSEMBLEE = ['Assemblea Ordinaria', 'Assemblea Straordinaria'];

    /** Campi che le persone leggono e firmano: dalla prima firma non cambiano più. */
    public const TESTO = ['titolo', 'numero', 'anno', 'data_riunione', 'tipo_riunione', 'presenti', 'ordine_del_giorno', 'deliberazioni'];

    protected $table = 'verbali';

    protected $fillable = [
        'associazione_id',
        'titolo',
        'numero',
        'anno',
        'data_riunione',
        'tipo_riunione',
        'presenti',
        'ordine_del_giorno',
        'deliberazioni',
        'allegati',
        'approvato',
        'approvato_da',
        'data_approvazione',
        'evento_id',
        'visibile_ai_soci',
    ];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'anno' => 'integer',
            'data_riunione' => 'date',
            'approvato' => 'boolean',
            'data_approvazione' => 'date',
            'visibile_ai_soci' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Verbale $verbale): void {
            if ($verbale->isDirty(self::TESTO)) {
                $verbale->controllaNonFirmato();
            }
        });
        static::deleting(function (Verbale $verbale): void {
            if (! $verbale->trashed()) {
                $verbale->controllaNonFirmato();
            }
        });
    }

    /** Almeno una firma, con codice o su carta. */
    public function firmato(): bool
    {
        return $this->firmatari()->withoutGlobalScopes()->whereNotNull('firmato_at')->exists();
    }

    /** Hanno firmato tutti quelli previsti, e almeno uno era previsto. */
    public function firmatoDaTutti(): bool
    {
        $firme = $this->relationLoaded('firmatari') ? $this->firmatari : $this->firmatari()->withoutGlobalScopes()->get();

        return $firme->isNotEmpty() && $firme->every(fn (VerbaleFirmatario $f): bool => $f->firmato_at !== null);
    }

    /** Non più una bozza: si può mandare a un archivio esterno. */
    public function definitivo(): bool
    {
        return $this->approvato || $this->firmatoDaTutti();
    }

    /** @throws ValidationException */
    public function controllaNonFirmato(): void
    {
        if ($this->firmato()) {
            throw ValidationException::withMessages(['verbale' => 'Il verbale è già firmato: testo e allegati non si cambiano. Per correggerlo usa «Riapri», che annulla le firme.']);
        }
    }

    /** Come si chiama nelle email e nella pagina di firma. */
    public function nomeCompleto(): string
    {
        return ($this->numero_completo === null ? 'Verbale' : 'Verbale n. '.$this->numero_completo).': '.$this->titolo;
    }

    /**
     * Numero di protocollo per anno, es. "3/2026" (f.17);
     * null se il verbale non è ancora numerato.
     */
    public function getNumeroCompletoAttribute(): ?string
    {
        if ($this->numero === null || $this->anno === null) {
            return null;
        }

        return $this->numero.'/'.$this->anno;
    }

    /**
     * Prossimo numero progressivo per l'anno nel tenant corrente (f.17).
     * Da chiamare dentro una transaction in caso di scritture concorrenti
     * (unique a DB su associazione+anno+numero come rete di sicurezza).
     */
    public static function prossimoNumero(int $anno): int
    {
        // withTrashed: i verbali nel cestino conservano il loro numero e restano
        // nell'unique associazione+anno+numero, quindi vanno contati.
        return (int) static::withTrashed()->where('anno', $anno)->max('numero') + 1;
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function approvatoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'approvato_da');
    }

    /**
     * Evento collegato (es. assemblea, f.17).
     *
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }

    /**
     * @return HasMany<VerbaleFirmatario, $this>
     */
    public function firmatari(): HasMany
    {
        return $this->hasMany(VerbaleFirmatario::class, 'verbale_id');
    }

    /**
     * Verbali di assemblea approvati che l'associazione mostra ai soci.
     *
     * @param  Builder<Verbale>  $query
     * @return Builder<Verbale>
     */
    public function scopePerSoci(Builder $query): Builder
    {
        return $query->where('visibile_ai_soci', true)->where('approvato', true)->whereIn('tipo_riunione', self::ASSEMBLEE);
    }

    /**
     * Verbali di un anno: i più vecchi non hanno numero né anno, conta la riunione.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDellAnno(Builder $query, int $anno): void
    {
        $query->where(fn (Builder $q) => $q->where('anno', $anno)->orWhere(fn (Builder $v) => $v->whereNull('anno')->whereYear('data_riunione', $anno)));
    }

    /**
     * Azzera lo stato di approvazione (usato alla modifica di un verbale
     * approvato: irrigidimento consigliato dalla spec §6).
     */
    public function azzeraApprovazione(): void
    {
        $this->approvato = false;
        $this->approvato_da = null;
        $this->data_approvazione = null;
        // I soci leggono solo il testo approvato
        $this->visibile_ai_soci = false;
    }
}
