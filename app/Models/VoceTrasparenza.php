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

    protected static function booted(): void
    {
        static::creating(function (self $voce): void {
            $voce->da_prima_nota = $voce->movimento_id !== null;
        });
    }

    protected function casts(): array
    {
        return ['da_prima_nota' => 'boolean', 'importo' => 'decimal:2', 'incassato_il' => 'date'];
    }

    /** @return BelongsTo<ElencoTrasparenza, $this> */
    public function elenco(): BelongsTo
    {
        return $this->belongsTo(ElencoTrasparenza::class, 'elenco_id');
    }

    /** @return BelongsTo<Movimento, $this> */
    public function movimento(): BelongsTo
    {
        return $this->belongsTo(Movimento::class, 'movimento_id');
    }

    /**
     * Dopo aver preparato l'elenco il movimento è stato corretto o eliminato.
     */
    public function diversaDallaPrimaNota(): bool
    {
        if ($this->movimento === null) {
            return $this->da_prima_nota;
        }

        return $this->movimento->importo !== $this->importo || $this->movimento->data->toDateString() !== $this->incassato_il?->toDateString();
    }

    /** Quanto vale oggi per l'anno dell'elenco: per le voci prese dalla prima nota conta il movimento. */
    public function importoAttuale(int $anno): float
    {
        if (! $this->da_prima_nota) {
            return (float) $this->importo;
        }

        return $this->movimento?->data->year === $anno ? (float) $this->movimento->importo : 0.0;
    }
}
