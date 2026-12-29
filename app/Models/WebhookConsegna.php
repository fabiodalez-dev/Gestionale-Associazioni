<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Avviso mandato a un webhook, con l'esito. Contiene dati personali: si
 * elimina dopo 30 giorni.
 */
class WebhookConsegna extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use MassPrunable;

    public const GIORNI = 30;

    protected $table = 'webhook_consegne';

    protected $attributes = [
        'stato' => 'in_attesa',
        'tentativi' => 0,
    ];

    protected $fillable = [
        'associazione_id',
        'webhook_id',
        'evento',
        'contenuto',
        'stato',
        'tentativi',
        'codice_http',
        'errore',
    ];

    protected function casts(): array
    {
        return [
            'contenuto' => 'encrypted',
            'tentativi' => 'integer',
            'codice_http' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<WebhookUscita, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(WebhookUscita::class, 'webhook_id');
    }

    /**
     * Non riuscite, prove escluse. Quelle in attesa solo se hanno già fallito
     * una volta e nessuno le sta mandando in questo momento.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDaRiprovare(Builder $query): void
    {
        $query->where('evento', '!=', 'prova')->where(fn (Builder $q) => $q->where('stato', 'fallita')
            ->orWhere(fn (Builder $q) => $q->where('stato', 'in_attesa')->where('tentativi', '>=', 1)->where('updated_at', '<', now()->subMinute())));
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('created_at', '<', now()->subDays(self::GIORNI));
    }
}
