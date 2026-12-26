<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Controllo di un'attrezzatura (revisione, assicurazione, batteria): ogni
 * tanti mesi o una volta sola. Senza prossima data non c'è niente da fare.
 */
class ControlloAttrezzatura extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'controlli_attrezzatura';

    protected $fillable = [
        'associazione_id', 'attrezzatura_id', 'tipo', 'ogni_mesi', 'prossima_data', 'fornitore', 'costo_previsto', 'promemoria_giorni',
    ];

    protected static function booted(): void
    {
        // Data o anticipo nuovi: il promemoria riparte
        static::updating(function (self $controllo): void {
            if ($controllo->isDirty(['prossima_data', 'promemoria_giorni'])) {
                $controllo->promemoria_inviato_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'ogni_mesi' => 'integer',
            'prossima_data' => 'date',
            'costo_previsto' => 'decimal:2',
            'promemoria_giorni' => 'integer',
            'promemoria_inviato_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Attrezzatura, $this>
     */
    public function attrezzatura(): BelongsTo
    {
        return $this->belongsTo(Attrezzatura::class, 'attrezzatura_id');
    }

    public function scaduto(): bool
    {
        return $this->prossima_data !== null && $this->prossima_data->toDateString() < now('Europe/Rome')->toDateString();
    }

    /**
     * Con una data, su beni che ci sono ancora.
     *
     * @param  Builder<ControlloAttrezzatura>  $query
     * @return Builder<ControlloAttrezzatura>
     */
    public function scopeDaFare(Builder $query): Builder
    {
        return $query->whereNotNull('prossima_data')
            ->whereHas('attrezzatura', fn (Builder $q) => $q->where('stato', '!=', Attrezzatura::STATO_PERSO));
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->daFare()
            ->whereDate('prossima_data', '>=', Carbon::parse($dal)->toDateString())->whereDate('prossima_data', '<=', Carbon::parse($al)->toDateString())
            ->with('attrezzatura')->get()
            ->map(fn (self $c) => [
                'titolo' => $c->tipo.' — '.$c->attrezzatura?->nome,
                'dettaglio' => (string) $c->fornitore,
                'data' => $c->prossima_data,
                'url' => route('attrezzature.show', $c->attrezzatura_id),
            ])->values()->all();
    }
}
