<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dispositivo di un socio che riceve le notifiche push.
 */
class IscrizionePush extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'iscrizioni_push';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'impronta',
        'endpoint',
        'p256dh',
        'auth',
    ];

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
