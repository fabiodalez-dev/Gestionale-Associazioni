<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passkeys\Passkey;

/**
 * Passkey di un socio (#420). Senza il filtro dell'associazione: all'accesso si
 * cerca dal solo identificativo, unico in tutta l'installazione, e chi entra
 * può avere aperto nello stesso browser il pannello di un'altra. Per il resto
 * si passa sempre da `$socio->passkeys()`.
 */
class PasskeySocio extends Passkey
{
    use HasUuids;

    protected $table = 'passkey_soci';

    protected $hidden = ['credential_id', 'credential'];

    protected static function booted(): void
    {
        static::creating(function (self $passkey): void {
            $passkey->setAttribute('associazione_id', $passkey->user()->value('associazione_id'));
        });
    }

    /**
     * Il socio; il nome è quello che si aspetta la libreria.
     *
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(self::proprietario(), 'socio_id')->withoutGlobalScopes();
    }

    /** @return class-string<Model> */
    private static function proprietario(): string
    {
        return Socio::class;
    }
}
