<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cosa si misura in un progetto: kg di rifiuti, km di sentieri, alberi (#423).
 * Il valore raggiunto è la somma delle rilevazioni, così ogni anno conta il suo.
 */
class IndicatoreProgetto extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const MASSIMO = 30;

    protected $table = 'progetti_indicatori';

    protected $fillable = ['associazione_id', 'progetto_id', 'nome', 'unita', 'valore_previsto', 'pubblico', 'ordine'];

    protected function casts(): array
    {
        return ['valore_previsto' => 'decimal:2', 'pubblico' => 'boolean', 'ordine' => 'integer'];
    }

    /** @return BelongsTo<Progetto, $this> */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /** @return HasMany<RilevazioneIndicatore, $this> */
    public function rilevazioni(): HasMany
    {
        return $this->hasMany(RilevazioneIndicatore::class, 'indicatore_id')->orderByDesc('data')->orderByDesc('created_at');
    }

    /**
     * Quelli che l'associazione ha scelto di mostrare, di progetti non in bozza.
     *
     * @param  Builder<self>  $query
     */
    public function scopePubblicati(Builder $query): void
    {
        $query->where('pubblico', true)
            ->whereHas('progetto', fn (Builder $q) => $q->withoutGlobalScopes()->where('stato', '!=', Progetto::STATO_BOZZA));
    }

    public function raggiunto(): float
    {
        return round((float) $this->rilevazioni->sum(fn (RilevazioneIndicatore $r): float => (float) $r->valore), 2);
    }

    /** Quanto si è fatto del previsto, in percentuale; null se non c'è un previsto. */
    public function percentuale(): ?int
    {
        // In centesimi interi: con i decimali 57 su 100 diventerebbe 56%
        $previsto = (int) round((float) $this->valore_previsto * 100);

        return $previsto > 0 ? intdiv((int) round($this->raggiunto() * 100) * 100, $previsto) : null;
    }

    /**
     * «1.250,5»: senza zeri inutili dopo la virgola.
     *
     * @api usata dalle viste
     */
    public static function numero(float|string $valore): string
    {
        return rtrim(rtrim(number_format((float) $valore, 2, ',', '.'), '0'), ',');
    }
}
