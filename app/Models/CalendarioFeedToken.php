<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Token del feed iCalendar personale (issue #38).
 *
 * Nel database c'è solo lo sha256 del token: il valore in chiaro esce una
 * volta sola da genera(), che revoca anche il token attivo precedente
 * dello stesso proprietario (un solo URL valido per persona).
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $proprietario_type
 * @property string $proprietario_id
 * @property string $token_hash
 * @property ?Carbon $created_at
 * @property ?Carbon $last_used_at
 * @property ?Carbon $revoked_at
 */
class CalendarioFeedToken extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const UPDATED_AT = null;

    /** Lunghezza del token in chiaro (caratteri esadecimali). */
    public const LUNGHEZZA = 64;

    protected $table = 'calendario_feed_tokens';

    protected $fillable = [
        'associazione_id',
        'proprietario_type',
        'proprietario_id',
        'token_hash',
        'last_used_at',
        'revoked_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function proprietario(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<CalendarioFeedToken>  $query
     * @return Builder<CalendarioFeedToken>
     */
    public function scopeAttivi(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    /**
     * @param  Builder<CalendarioFeedToken>  $query
     * @return Builder<CalendarioFeedToken>
     */
    public function scopeDi(Builder $query, Utente|Socio $proprietario): Builder
    {
        return $query->where('proprietario_type', $proprietario->getMorphClass())
            ->where('proprietario_id', $proprietario->getKey());
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Genera (o rigenera) il token del proprietario: revoca quello attivo e
     * restituisce il nuovo token IN CHIARO, da mostrare una volta sola.
     */
    public static function genera(Utente|Socio $proprietario, string $associazioneId): string
    {
        static::revoca($proprietario, $associazioneId);

        $token = Str::lower(bin2hex(random_bytes(self::LUNGHEZZA / 2)));

        static::query()->forAssociazione($associazioneId)->create([
            'associazione_id' => $associazioneId,
            'proprietario_type' => $proprietario->getMorphClass(),
            'proprietario_id' => $proprietario->getKey(),
            'token_hash' => static::hash($token),
        ]);

        return $token;
    }

    /**
     * Revoca il token attivo del proprietario (se c'è). Ritorna true se ne
     * ha revocato almeno uno.
     */
    public static function revoca(Utente|Socio $proprietario, string $associazioneId): bool
    {
        return static::query()->forAssociazione($associazioneId)
            ->di($proprietario)
            ->attivi()
            ->update(['revoked_at' => now()]) > 0;
    }

    /**
     * Revoca i token attivi del proprietario in tutti i tenant: cambio o
     * recupero password, disattivazione, perdita dell'accesso. Come per i
     * token API, l'URL del calendario non sopravvive a questi eventi.
     */
    public static function revocaTutti(Utente|Socio $proprietario): int
    {
        return static::allTenants()
            ->di($proprietario)
            ->attivi()
            ->update(['revoked_at' => now()]);
    }

    /**
     * Token attivo del proprietario (senza il valore in chiaro).
     */
    public static function attivoDi(Utente|Socio $proprietario, string $associazioneId): ?self
    {
        return static::query()->forAssociazione($associazioneId)
            ->di($proprietario)
            ->attivi()
            ->latest('created_at')
            ->first();
    }

    /**
     * Risolve un token in chiaro (feed pubblico, nessun tenant nel
     * contesto): null se inesistente o revocato.
     */
    public static function risolvi(string $token): ?self
    {
        if (preg_match('/^[a-f0-9]{'.self::LUNGHEZZA.'}$/', $token) !== 1) {
            return null;
        }

        return static::allTenants()
            ->attivi()
            ->where('token_hash', static::hash($token))
            ->first();
    }
}
