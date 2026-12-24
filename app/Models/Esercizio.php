<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chiusura di un esercizio: finché non è riaperta, i movimenti del periodo
 * non si aggiungono, non si modificano e non si eliminano (Movimento).
 */
class Esercizio extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'esercizi';

    protected $fillable = ['associazione_id', 'dal', 'al', 'chiuso_il', 'chiuso_da', 'riunione_id', 'rendiconto', 'riaperto_il', 'riaperto_da', 'motivo_riapertura'];

    protected function casts(): array
    {
        return ['dal' => 'date', 'al' => 'date', 'chiuso_il' => 'datetime', 'riaperto_il' => 'datetime', 'rendiconto' => 'array'];
    }

    /**
     * @param  Builder<Esercizio>  $query
     * @return Builder<Esercizio>
     */
    public function scopeChiusi(Builder $query): Builder
    {
        return $query->whereNull('riaperto_il');
    }

    /** Chiusura in vigore che comprende il giorno; con $blocca legge l'ultimo stato confermato. */
    public static function chiusoIl(string $associazioneId, \DateTimeInterface|string $giorno, bool $blocca = false): ?self
    {
        $giorno = is_string($giorno) ? substr($giorno, 0, 10) : $giorno->format('Y-m-d');

        return self::query()->withoutGlobalScopes()->chiusi()->where('associazione_id', $associazioneId)
            ->whereDate('dal', '<=', $giorno)->whereDate('al', '>=', $giorno)
            ->when($blocca, fn (Builder $q) => $q->sharedLock())->first();
    }

    public function etichetta(): string
    {
        return $this->dal->format('Y') === $this->al->format('Y') ? $this->dal->format('Y') : $this->dal->format('Y').'/'.$this->al->format('Y');
    }

    /** @return BelongsTo<Utente, $this> */
    public function chiusoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'chiuso_da');
    }

    /** @return BelongsTo<Utente, $this> */
    public function riapertoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'riaperto_da');
    }

    /** @return BelongsTo<Riunione, $this> */
    public function riunione(): BelongsTo
    {
        return $this->belongsTo(Riunione::class, 'riunione_id');
    }
}
