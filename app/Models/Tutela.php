<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Tutela extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'tutele';

    protected $fillable = [
        'associazione_id', 'account_id', 'socio_id', 'valida_dal', 'valida_al',
        'verificata_at', 'creata_da', 'revocata_at', 'revocata_da',
    ];

    protected $casts = [
        'valida_dal' => 'date',
        'valida_al' => 'date',
        'verificata_at' => 'datetime',
        'revocata_at' => 'datetime',
    ];

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /** @return Builder<self> */
    public static function attivePer(Account $account): Builder
    {
        $oggi = today();

        return self::forAssociazione($account->associazione_id)
            ->where('account_id', $account->id)
            ->whereNull('revocata_at')
            ->whereDate('valida_dal', '<=', $oggi->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('valida_al')->orWhereDate('valida_al', '>=', $oggi->toDateString()))
            ->whereHas('socio', fn (Builder $query) => $query
                ->where('associazione_id', $account->associazione_id)
                ->whereDate('data_nascita', '>', $oggi->copy()->subYearsNoOverflow(18)->toDateString())
                ->whereDate('data_nascita', '<=', $oggi->toDateString()));
    }
}
