<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;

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
        return self::attive($account->associazione_id)->where('account_id', $account->id);
    }

    /** Il minore ha almeno un tutore che oggi può agire dal proprio account. */
    public static function haTutoreAttivo(string $associazioneId, string $socioId): bool
    {
        return self::attive($associazioneId)
            ->where('socio_id', $socioId)
            ->whereIn('account_id', Account::forAssociazione($associazioneId)
                ->where('attivo', true)->whereNotNull('email_verified_at')->select('id'))
            ->exists();
    }

    /** @return Builder<self> tutele con il minorenne già caricato, qualunque sede segua chi è entrato nel gestionale */
    private static function attive(string $associazioneId): Builder
    {
        $oggi = today();

        return self::forAssociazione($associazioneId)
            ->with(['socio' => fn (Relation $query) => $query->withoutGlobalScopes(['associazione', 'sede'])])
            ->whereNull('revocata_at')
            ->whereDate('valida_dal', '<=', $oggi->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('valida_al')->orWhereDate('valida_al', '>=', $oggi->toDateString()))
            // L'associazione è già scritta: chi è entrato altrove nello stesso browser non la cambia
            ->whereHas('socio', fn (Builder $query) => $query->withoutGlobalScopes(['associazione', 'sede'])
                ->where('associazione_id', $associazioneId)
                ->whereDate('data_nascita', '>', $oggi->copy()->subYearsNoOverflow(18)->toDateString())
                ->whereDate('data_nascita', '<=', $oggi->toDateString()));
    }
}
