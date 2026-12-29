<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Accesso di una persona dello staff da un browser («Dove sei connesso» nel
 * profilo). Le sessioni di Laravel possono stare su file: qui c'è l'elenco, e
 * una riga chiusa rende inutilizzabile la sessione alla richiesta successiva.
 *
 * Come Utente non ha lo scope dell'associazione: la riga è della persona e si
 * cerca sempre a partire da lei.
 *
 * @property string $utente_id
 * @property string $dispositivo
 * @property string $descrizione
 * @property ?string $ip
 * @property bool $ricordami
 * @property Carbon $ultimo_uso_at
 * @property ?Carbon $chiusa_il
 * @property ?string $oidc_issuer provider con cui è entrata, null se con la password o con Google
 * @property ?string $oidc_sid la sua sessione presso il provider, se l'ha detta
 */
class SessioneStaff extends Model
{
    use HasUuids;

    protected $table = 'sessioni_staff';

    protected $fillable = ['utente_id', 'dispositivo', 'descrizione', 'ip', 'ricordami', 'ultimo_uso_at', 'chiusa_il', 'oidc_issuer', 'oidc_sid'];

    protected function casts(): array
    {
        return ['ricordami' => 'boolean', 'ultimo_uso_at' => 'datetime', 'chiusa_il' => 'datetime'];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDi(Builder $query, Utente $utente): Builder
    {
        return $query->where('utente_id', $utente->id);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAperte(Builder $query): Builder
    {
        return $query->whereNull('chiusa_il');
    }
}
