<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Tag che raggruppa associazioni. È dell'installazione, non di
 * un'associazione: lo crea e lo vede solo il super admin. Non c'entra con
 * Tag, che è dei soci.
 *
 * @property string $nome
 * @property-read Collection<int, Associazione> $associazioni
 */
class TagAssociazione extends Model
{
    use HasUuids;

    protected $table = 'tag_associazioni';

    protected $fillable = ['nome'];

    /** @return BelongsToMany<Associazione, $this> */
    public function associazioni(): BelongsToMany
    {
        return $this->belongsToMany(Associazione::class, 'associazione_tag', 'tag_associazione_id', 'associazione_id');
    }

    /** I tag e la scelta di un tag servono solo a chi ha più associazioni, o ha già dei tag. */
    public static function servono(): bool
    {
        return Associazione::query()->count() > 1 || self::query()->exists();
    }
}
