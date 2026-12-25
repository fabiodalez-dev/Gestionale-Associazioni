<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una quota dentro un pagamento unico, con l'importo fermato all'avvio. */
class PagamentoCumulativoRiga extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const PAGATA = 'pagata';

    public const DA_VERIFICARE = 'da_verificare';

    protected $table = 'pagamento_cumulativo_righe';

    protected $fillable = ['associazione_id', 'pagamento_cumulativo_id', 'quota_id', 'socio_id', 'posizione', 'descrizione', 'importo', 'esito'];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2', 'posizione' => 'integer'];
    }

    public function centesimi(): int
    {
        return (int) round((float) $this->importo * 100);
    }

    /** @return BelongsTo<Quota, $this> */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class);
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }
}
