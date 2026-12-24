<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Incasso passato da un gateway: quanto ha trattenuto e con quale accredito è arrivato in banca. */
class IncassoOnline extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const GATEWAY = ['stripe' => 'Stripe', 'paypal' => 'PayPal', 'satispay' => 'Satispay'];

    protected $table = 'incassi_online';

    protected $fillable = ['associazione_id', 'movimento_id', 'gateway', 'transazione', 'data', 'lordo', 'commissione', 'commissione_ricavata', 'giroconto_id'];

    protected function casts(): array
    {
        return ['data' => 'date', 'lordo' => 'decimal:2', 'commissione' => 'decimal:2', 'commissione_ricavata' => 'boolean'];
    }

    /** @return BelongsTo<Movimento, $this> */
    public function movimento(): BelongsTo
    {
        return $this->belongsTo(Movimento::class, 'movimento_id');
    }

    /** @return BelongsTo<Giroconto, $this> */
    public function giroconto(): BelongsTo
    {
        return $this->belongsTo(Giroconto::class, 'giroconto_id');
    }
}
