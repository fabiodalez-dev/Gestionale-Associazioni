<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ChiestaDaUnSocio;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Posti in auto offerti da chi va a un evento o a una gara. Se guida un genitore, il socio è il figlio. */
class PassaggioAuto extends Model
{
    use BelongsToAssociazione;
    use ChiestaDaUnSocio;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'passaggi_auto';

    protected $attributes = ['da_tutore' => false];

    protected $fillable = ['associazione_id', 'evento_id', 'convocazione_id', 'socio_id', 'account_id', 'da_tutore', 'posti', 'partenza', 'nota', 'telefono'];

    /** @var list<string> */
    protected array $activityLogExcept = ['partenza', 'nota', 'telefono'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean', 'posti' => 'integer'];
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<PostoAuto, $this> */
    public function occupati(): HasMany
    {
        return $this->hasMany(PostoAuto::class, 'passaggio_id');
    }

    public function liberi(): int
    {
        return max(0, $this->posti - $this->occupati->count());
    }

    /** Chi guida davvero: il genitore, se il passaggio è scritto per un minorenne. */
    public function guida(): string
    {
        return ($this->da_tutore ? $this->account?->nome_completo : null) ?? $this->socio->nome_completo ?? __('Un socio');
    }
}
