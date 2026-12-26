<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Versione datata di un testo dell'associazione. Dopo la pubblicazione il
 * testo non cambia più: per correggerlo si fa una versione nuova.
 */
class VersioneTesto extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPO_INFORMATIVA = 'informativa';

    public const TIPI = [
        self::TIPO_INFORMATIVA => 'Informativa sulla privacy',
        'regolamento' => 'Regolamento',
        'codice_condotta' => 'Codice di condotta',
    ];

    /** Quello che una persona ha letto quando ha confermato. */
    private const FERMI = ['associazione_id', 'tipo', 'numero', 'titolo', 'testo', 'novita', 'valida_dal', 'chiedi_presa_visione', 'pubblicata_at'];

    protected $table = 'versioni_testo';

    protected $fillable = [
        'associazione_id', 'tipo', 'numero', 'titolo', 'testo', 'novita', 'valida_dal', 'chiedi_presa_visione',
        'pubblicata_at', 'avviso_inviato_at', 'promemoria', 'promemoria_inviato_at',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['testo', 'novita'];

    protected static function booted(): void
    {
        static::updating(function (self $versione): void {
            if ($versione->getOriginal('pubblicata_at') !== null && $versione->isDirty(self::FERMI)) {
                throw new LogicException('Una versione pubblicata non si modifica: fanne una nuova.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'numero' => 'integer', 'valida_dal' => 'date', 'chiedi_presa_visione' => 'boolean', 'pubblicata_at' => 'datetime',
            'avviso_inviato_at' => 'datetime', 'promemoria' => 'boolean', 'promemoria_inviato_at' => 'datetime',
        ];
    }

    /** @return HasMany<PresaVisione, $this> */
    public function prese(): HasMany
    {
        return $this->hasMany(PresaVisione::class, 'versione_id');
    }

    /**
     * L'ultima versione pubblicata di ogni testo.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCorrenti(Builder $query): void
    {
        $this->senzaSuccessive($query);
    }

    /**
     * Quelle che un socio può leggere oggi: l'ultima e, finché la nuova non
     * entra in vigore, anche quella che vale ancora. Una versione futura già
     * sostituita non è mai stata in vigore e non si legge.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLeggibili(Builder $query): void
    {
        $oggi = now('Europe/Rome')->toDateString();
        $query->where(fn (Builder $q) => $q->where(fn (Builder $ultima) => $this->senzaSuccessive($ultima))
            ->orWhere(fn (Builder $vale) => $this->senzaSuccessive($vale->whereDate('versioni_testo.valida_dal', '<=', $oggi), $oggi)));
    }

    /**
     * @param  Builder<self>  $query
     * @param  string|null  $inVigoreIl  conta solo le successive già in vigore quel giorno
     */
    private function senzaSuccessive(Builder $query, ?string $inVigoreIl = null): void
    {
        $query->whereNotNull('versioni_testo.pubblicata_at')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('versioni_testo as dopo')
            ->whereColumn('dopo.associazione_id', 'versioni_testo.associazione_id')
            ->whereColumn('dopo.tipo', 'versioni_testo.tipo')
            ->whereColumn('dopo.numero', '>', 'versioni_testo.numero')
            ->when($inVigoreIl !== null, fn ($q) => $q->whereDate('dopo.valida_dal', '<=', $inVigoreIl)));
    }

    public function corrente(): bool
    {
        return self::allTenants()->correnti()->whereKey($this->id)->exists();
    }

    public function nonAncoraInVigore(): bool
    {
        return $this->valida_dal !== null && $this->valida_dal->toDateString() > now('Europe/Rome')->toDateString();
    }

    public function leggibile(): bool
    {
        return self::allTenants()->leggibili()->whereKey($this->id)->exists();
    }
}
