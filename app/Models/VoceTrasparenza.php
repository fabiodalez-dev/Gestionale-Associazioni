<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riga di un elenco: chi ha dato il contributo, oppure la carica o la persona
 * che ha ricevuto il compenso.
 */
class VoceTrasparenza extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'voci_trasparenza';

    protected $fillable = ['associazione_id', 'elenco_id', 'soggetto', 'codice_fiscale', 'importo', 'incassato_il', 'causale', 'movimento_id'];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2', 'incassato_il' => 'date'];
    }

    /** @return BelongsTo<ElencoTrasparenza, $this> */
    public function elenco(): BelongsTo
    {
        return $this->belongsTo(ElencoTrasparenza::class, 'elenco_id');
    }
}
