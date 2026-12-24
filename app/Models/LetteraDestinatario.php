<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Socio a cui è stata preparata una lettera. */
class LetteraDestinatario extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'lettera_destinatari';

    protected $fillable = ['associazione_id', 'lettera_id', 'socio_id', 'quota_id', 'importo'];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2'];
    }

    /** @return BelongsTo<Lettera, $this> */
    public function lettera(): BelongsTo
    {
        return $this->belongsTo(Lettera::class, 'lettera_id');
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
