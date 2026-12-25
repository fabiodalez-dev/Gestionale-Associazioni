<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dimissioni chieste online. Non cambiano lo stato del socio: lo fa la
 * segreteria registrando la cessazione. Fino ad allora si possono ritirare.
 */
class RichiestaRecesso extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use MassPrunable;
    use NelPerimetroSedeTramite;

    protected $table = 'richieste_recesso';

    protected $fillable = [
        'associazione_id', 'socio_id', 'account_id', 'da_tutore', 'richiedente', 'motivo',
        'confermata_at', 'ritirata_at', 'ritirata_da', 'registrata_at', 'cessazione_id',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['motivo', 'richiedente'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean', 'confermata_at' => 'datetime', 'ritirata_at' => 'datetime', 'registrata_at' => 'datetime'];
    }

    /**
     * Confermate, non ritirate e non ancora registrate.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAperte(Builder $query): void
    {
        $query->whereNotNull('confermata_at')->whereNull('ritirata_at')->whereNull('registrata_at');
    }

    /**
     * Mai confermate dal link: dopo un giorno non servono più.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::allTenants()->whereNull('confermata_at')->where('created_at', '<', now()->subDay());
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

    /** @return BelongsTo<Cessazione, $this> */
    public function cessazione(): BelongsTo
    {
        return $this->belongsTo(Cessazione::class);
    }

    /** Chi l'ha scritta può ancora agire per il socio: per un tutore, se la tutela vale ancora. */
    public function autoreValido(): bool
    {
        if (! $this->da_tutore) {
            return true;
        }
        $account = Account::allTenants()->find($this->account_id);

        return $account !== null && $account->isAttivo() && Tutela::attivePer($account)->where('socio_id', $this->socio_id)->exists();
    }

    /** Dove rispondere, anche dopo la cessazione; null se chi ha scritto non può più agire per il socio. */
    public function indirizzo(): ?string
    {
        $account = $this->account_id === null ? null : Account::allTenants()->find($this->account_id);
        if ($this->da_tutore) {
            return $this->autoreValido() ? $account?->email : null;
        }
        if ($account?->isAttivo()) {
            return $account->email;
        }
        $socio = Socio::allTenants()->withoutGlobalScope('sede')->find($this->socio_id);

        return $socio !== null && filled($socio->email) && ! $socio->emailNonFunziona() ? $socio->email : null;
    }
}
