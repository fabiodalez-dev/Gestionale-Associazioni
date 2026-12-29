<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\SpaziRisorse\CodiceAttrezzatura;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Attrezzatura dell'inventario (f.9 del piano "Organizzazione 3"):
 * quantità, stato di conservazione e ubicazione; la disponibilità per i
 * prestiti (f.10) è calcolata come quantita - prestiti attivi.
 *
 * Il codice inventario (ATT-000001, unico per associazione) identifica
 * l'attrezzatura nelle letture delle revisioni inventariali (issue #64):
 * se non viene inserito a mano lo assegna CodiceAttrezzatura alla creazione.
 */
class Attrezzatura extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;
    use InteractsWithMedia;

    public const COLLEZIONE_FOTO = 'foto';

    public const STATO_BUONO = 'buono';

    public const STATO_DA_RIPARARE = 'da_riparare';

    public const STATO_FUORI_USO = 'fuori_uso';

    /** Tutti i pezzi risultati mancanti a una revisione inventariale (issue #64). */
    public const STATO_PERSO = 'perso';

    public const STATI = [
        self::STATO_BUONO,
        self::STATO_DA_RIPARARE,
        self::STATO_FUORI_USO,
        self::STATO_PERSO,
    ];

    /** Stati in cui il bene è fermo: nessuno dei suoi pezzi si presta. */
    public const STATI_FERMI = [
        self::STATO_FUORI_USO,
        self::STATO_PERSO,
    ];

    protected $table = 'attrezzature';

    protected $fillable = [
        'associazione_id',
        'codice_inventario',
        'nome',
        'categoria',
        'descrizione',
        'quantita',
        'valore_unitario',
        'stato',
        'spazio_id',
        'ubicazione',
        'mezzo',
        'targa',
        'chilometri',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $attrezzatura): void {
            $codice = CodiceAttrezzatura::normalizza($attrezzatura->codice_inventario);

            $attrezzatura->codice_inventario = $codice !== ''
                ? $codice
                : app(CodiceAttrezzatura::class)->prossimo((string) $attrezzatura->associazione_id);
        });

        static::updating(function (self $attrezzatura): void {
            if ($attrezzatura->isDirty('codice_inventario')) {
                $codice = CodiceAttrezzatura::normalizza($attrezzatura->codice_inventario);
                $attrezzatura->codice_inventario = $codice !== '' ? $codice : null;
            }
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE_FOTO)->useDisk('media_private')->singleFile();
    }

    protected function casts(): array
    {
        return [
            'quantita' => 'integer',
            'valore_unitario' => 'decimal:2',
            'mezzo' => 'boolean',
            'chilometri' => 'integer',
        ];
    }

    /**
     * Categorie già usate nell'associazione corrente, per filtri e suggerimenti.
     *
     * @return list<string>
     */
    public static function categorieUsate(): array
    {
        return static::query()
            ->whereNotNull('categoria')
            ->where('categoria', '!=', '')
            ->distinct()
            ->orderBy('categoria')
            ->pluck('categoria')
            ->map(fn ($c) => (string) $c)
            ->values()
            ->all();
    }

    /**
     * Quantità in prestito non ancora restituita (f.10). Conta tutti i
     * prestiti, anche quelli a soci fuori dal perimetro di sede dell'utente:
     * è un vincolo dell'inventario, non un dato da mostrare.
     */
    public function quantitaInPrestito(): int
    {
        return (int) $this->prestiti()->withoutGlobalScope('sede')->attivi()->sum('quantita');
    }

    /** Se è già fuori per un prestito: uno che comincia più avanti non lo ferma oggi. */
    public function inPrestitoOra(): bool
    {
        return $this->prestiti()->withoutGlobalScope('sede')->attivi()->whereDate('dal', '<=', OraItaliana::adesso()->toDateString())->exists();
    }

    public function fermo(): bool
    {
        return in_array($this->stato, self::STATI_FERMI, true);
    }

    /**
     * Quantità disponibile per nuovi prestiti: quantita - prestiti attivi.
     * Un bene fermo, o un mezzo in viaggio, non è disponibile.
     */
    public function quantitaDisponibile(): int
    {
        if ($this->fermo() || ($this->mezzo && $this->viaggioAperto()->exists())) {
            return 0;
        }

        return max(0, (int) $this->quantita - $this->quantitaInPrestito());
    }

    /**
     * @return HasMany<PrestitoAttrezzatura, $this>
     */
    public function prestiti(): HasMany
    {
        return $this->hasMany(PrestitoAttrezzatura::class, 'attrezzatura_id');
    }

    /**
     * @return HasMany<ControlloAttrezzatura, $this>
     */
    public function controlli(): HasMany
    {
        return $this->hasMany(ControlloAttrezzatura::class, 'attrezzatura_id');
    }

    /**
     * @return HasMany<InterventoAttrezzatura, $this>
     */
    public function interventi(): HasMany
    {
        return $this->hasMany(InterventoAttrezzatura::class, 'attrezzatura_id');
    }

    /**
     * Fogli di viaggio, dal più recente.
     *
     * @return HasMany<ViaggioMezzo, $this>
     */
    public function viaggi(): HasMany
    {
        return $this->hasMany(ViaggioMezzo::class, 'attrezzatura_id')->orderByDesc('partito_il')->orderByDesc('km_partenza');
    }

    /**
     * @return HasOne<ViaggioMezzo, $this>
     */
    public function viaggioAperto(): HasOne
    {
        return $this->hasOne(ViaggioMezzo::class, 'attrezzatura_id')->whereNull('rientrato_il');
    }

    /**
     * Sede dello spazio in cui sta. Senza scope globali: per un utente
     * limitato alla sede A lo spazio della sede B sparirebbe.
     */
    public function sedeId(): ?string
    {
        $sedeId = $this->spazio_id === null ? null : Spazio::query()->withoutGlobalScopes()
            ->whereKey($this->spazio_id)
            ->where('associazione_id', $this->associazione_id)
            ->value('sede_id');

        return $sedeId === null ? null : (string) $sedeId;
    }

    /**
     * @return BelongsTo<Spazio, $this>
     */
    public function spazio(): BelongsTo
    {
        return $this->belongsTo(Spazio::class, 'spazio_id');
    }
}
