<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tariffa di un evento (adulto, bambino, socio) o extra facoltativo (pranzo, bus). */
class TariffaEvento extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'tariffe_evento';

    protected $attributes = ['extra' => false, 'riservata_soci' => false, 'attiva' => true];

    protected $fillable = ['associazione_id', 'evento_id', 'nome', 'prezzo', 'extra', 'riservata_soci', 'quantita_massima', 'attiva'];

    protected function casts(): array
    {
        return ['prezzo' => 'decimal:2', 'extra' => 'boolean', 'riservata_soci' => 'boolean', 'quantita_massima' => 'integer', 'attiva' => 'boolean'];
    }

    protected static function booted(): void
    {
        $allinea = function (self $tariffa): void {
            $evento = $tariffa->evento()->withoutGlobalScopes()->first();
            if ($evento === null) {
                return;
            }
            $prezzo = self::prezzoDa($evento->id);
            if ($prezzo !== null) {
                $evento->prezzo_senza_tariffe ??= $evento->prezzo;
                $evento->prezzo = $prezzo;
            } elseif ($evento->prezzo_senza_tariffe !== null) {
                // Tolta l'ultima tariffa torna il prezzo unico, non resta il più basso
                $evento->prezzo = $evento->prezzo_senza_tariffe;
                $evento->prezzo_senza_tariffe = null;
            }
            $evento->save();
        };
        static::saved($allinea);
        static::deleted($allinea);
    }

    /**
     * Prezzo «da» di un evento con tariffe: il più basso fra quelli a
     * pagamento, zero se i posti sono tutti gratuiti. Null senza tariffe.
     */
    public static function prezzoDa(string $eventoId): ?float
    {
        $prezzi = self::query()->withoutGlobalScopes()->where('evento_id', $eventoId)->where('attiva', true)->where('extra', false)->pluck('prezzo');

        return $prezzi->isEmpty() ? null : (float) ($prezzi->filter(fn ($p) => (float) $p > 0)->min() ?? 0);
    }

    /** @param Builder<self> $query */
    public function scopeAttive(Builder $query): void
    {
        $query->where('attiva', true);
    }

    /** @return BelongsTo<Evento, $this> */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }
}
