<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dove sta il denaro: cassa contanti, conto corrente, carta o conto dei
 * pagamenti online. Chi è limitato a una sede vede solo i conti di quella.
 */
class Conto extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSede;

    public const CASSA = 'cassa';

    public const TIPI = [self::CASSA => 'Cassa contanti', 'banca' => 'Conto corrente', 'carta' => 'Carta', 'online' => 'Pagamenti online'];

    protected $table = 'conti';

    protected $attributes = ['saldo_iniziale' => 0, 'attivo' => true];

    protected $fillable = ['associazione_id', 'sede_id', 'nome', 'tipo', 'iban', 'metodi', 'saldo_iniziale', 'saldo_dal', 'attivo'];

    protected function casts(): array
    {
        return ['saldo_iniziale' => 'decimal:2', 'saldo_dal' => 'date', 'attivo' => 'boolean'];
    }

    /**
     * Conto di un movimento secondo il metodo di pagamento: il primo conto
     * attivo che lo elenca, prima quelli della stessa sede.
     */
    public static function perMetodo(string $associazioneId, ?string $metodo, ?string $sedeId): ?string
    {
        $metodo = mb_strtolower(trim((string) $metodo));
        if ($metodo === '') {
            return null;
        }

        return self::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('attivo', true)
            ->where(fn ($q) => $q->whereNull('sede_id')->when($sedeId !== null, fn ($q) => $q->orWhere('sede_id', $sedeId)))
            ->orderBy('created_at')->orderBy('id')->get()
            ->sortByDesc(fn (self $c) => $c->sede_id !== null)
            ->first(fn (self $c) => in_array($metodo, $c->elencoMetodi(), true))?->id;
    }

    /** @return list<string> */
    public function elencoMetodi(): array
    {
        return array_values(array_filter(array_map(fn (string $m) => mb_strtolower(trim($m)), explode(',', (string) $this->metodi))));
    }

    /** @return BelongsTo<Sede, $this> */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /**
     * Tutti i movimenti del conto, anche di altre sedi: il saldo è uno solo.
     *
     * @return HasMany<Movimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(Movimento::class, 'conto_id')->withoutGlobalScope('sede');
    }

    /** @return HasMany<ContaCassa, $this> */
    public function conte(): HasMany
    {
        return $this->hasMany(ContaCassa::class, 'conto_id')->orderByDesc('data')->orderByDesc('created_at');
    }
}
