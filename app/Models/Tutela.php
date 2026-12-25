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

    /** L'indirizzo è di chi ha avuto la tutela di questo socio e oggi non l'ha più. */
    public static function finita(Socio $socio, string $email): bool
    {
        $account = Account::forAssociazione($socio->associazione_id)->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->select('id');

        return self::forAssociazione($socio->associazione_id)->where('socio_id', $socio->id)->whereIn('account_id', $account)->exists()
            && ! self::attive($socio->associazione_id)->where('socio_id', $socio->id)->whereIn('account_id', $account)->exists();
    }

    /** @return Builder<Account> */
    private static function accountValidi(string $associazioneId): Builder
    {
        return Account::forAssociazione($associazioneId)->where('attivo', true)->whereNotNull('email_verified_at')->select('id');
    }

    /** @return Builder<self> */
    private static function attive(string $associazioneId): Builder
    {
        $oggi = today();

        return self::forAssociazione($associazioneId)
            ->whereNull('revocata_at')
            ->whereDate('valida_dal', '<=', $oggi->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('valida_al')->orWhereDate('valida_al', '>=', $oggi->toDateString()))
            ->whereHas('socio', fn (Builder $query) => $query
                ->where('associazione_id', $associazioneId)
                ->whereDate('data_nascita', '>', $oggi->copy()->subYearsNoOverflow(18)->toDateString())
                ->whereDate('data_nascita', '<=', $oggi->toDateString()));
    }
}
