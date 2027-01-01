<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Support\OraItaliana;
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

    /** La tutela più vecchia ancora valida di un minorenne, con un account che funziona. */
    public static function perSocio(Socio $socio): ?self
    {
        return self::attive($socio->associazione_id)->where('socio_id', $socio->id)
            ->whereIn('account_id', self::accountValidi($socio->associazione_id))
            ->orderBy('valida_dal')->orderBy('id')->first();
    }

    /** Il minore ha almeno un tutore che oggi può agire dal proprio account. */
    public static function haTutoreAttivo(string $associazioneId, string $socioId): bool
    {
        return self::attive($associazioneId)
            ->where('socio_id', $socioId)
            ->whereIn('account_id', self::accountValidi($associazioneId))
            ->exists();
    }

    /** Quell'account oggi può ancora agire per quel minorenne: tutela valida e account che funziona. */
    public static function valePer(string $associazioneId, ?string $accountId, string $socioId): bool
    {
        return $accountId !== null && self::attive($associazioneId)
            ->where('socio_id', $socioId)
            ->where('account_id', $accountId)
            ->whereIn('account_id', self::accountValidi($associazioneId))
            ->exists();
    }

    /**
     * Si può scrivere al tutore all'indirizzo della scheda? Se per questo socio
     * una tutela è finita, solo quando è di chi ce l'ha oggi: l'indirizzo può
     * essere di chi l'ha persa, anche se nel suo account l'ha cambiato.
     */
    public static function indirizzoAffidabile(Socio $socio, string $email): bool
    {
        $sue = fn (): Builder => self::forAssociazione($socio->associazione_id)->where('socio_id', $socio->id);
        if (! $sue()->where(fn (Builder $q) => $q->whereNotNull('revocata_at')->orWhereDate('valida_al', '<', OraItaliana::oggi()->toDateString()))->exists()) {
            return true;
        }

        return self::attive($socio->associazione_id)->where('socio_id', $socio->id)
            ->whereIn('account_id', Account::forAssociazione($socio->associazione_id)->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->select('id'))
            ->exists();
    }

    /** @return Builder<Account> */
    private static function accountValidi(string $associazioneId): Builder
    {
        return Account::forAssociazione($associazioneId)->where('attivo', true)->whereNotNull('email_verified_at')->select('id');
    }

    /** @return Builder<self> tutele con il minorenne già caricato, qualunque sede segua chi è entrato nel gestionale */
    private static function attive(string $associazioneId): Builder
    {
        $oggi = OraItaliana::giorno();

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
