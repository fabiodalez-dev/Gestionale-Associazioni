<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use App\Support\ScorporoIva;
use App\Support\TotaleDistinta;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bonifici da caricare in banca con un file solo. Scaricare il file non paga
 * niente: rimborsi e fatture risultano pagati quando la banca li ha eseguiti.
 */
class DistintaBonifici extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'distinte_bonifici';

    protected $fillable = [
        'associazione_id',
        'conto_id',
        'iban',
        'esecuzione_il',
        'messaggio',
        'totale',
        'eseguita_il',
    ];

    protected function casts(): array
    {
        return [
            'esecuzione_il' => 'date',
            'totale' => 'decimal:2',
            'eseguita_il' => 'date',
        ];
    }

    /** @return HasMany<Bonifico, $this> */
    public function bonifici(): HasMany
    {
        return $this->hasMany(Bonifico::class, 'distinta_id');
    }

    /** @return BelongsTo<Conto, $this> */
    public function conto(): BelongsTo
    {
        return $this->belongsTo(Conto::class, 'conto_id');
    }

    /** Giorno in cui è nata, in Italia: created_at è in UTC. */
    public function nataIl(): string
    {
        return $this->created_at?->copy()->timezone(OraItaliana::FUSO)->toDateString() ?? $this->esecuzione_il->toDateString();
    }

    /** Totale addebitato dalla banca: i bonifici respinti o annullati non contano. */
    public function addebitato(): float
    {
        return $this->bonifici->whereNotIn('esito', [Bonifico::ESITO_RESPINTO, Bonifico::ESITO_ANNULLATO])
            ->sum(fn (Bonifico $b) => ScorporoIva::inCentesimi($b->importo)) / 100;
    }

    /**
     * Totale senza i bonifici respinti o annullati, per le pagine.
     *
     * @api usato dalle viste
     */
    public function totaleScritto(): string
    {
        return TotaleDistinta::scritto($this->totale, $this->addebitato(), [
            'respinto' => $this->bonifici->where('esito', Bonifico::ESITO_RESPINTO)->count(),
            'annullato' => $this->bonifici->where('esito', Bonifico::ESITO_ANNULLATO)->count(),
        ]);
    }

    /** La banca ha già risposto per almeno un bonifico, anche solo respingendolo: il file non si rifà e la distinta non si elimina. */
    public function iniziata(): bool
    {
        return $this->eseguita_il !== null || $this->bonifici()->where('esito', '!=', Bonifico::ESITO_IN_CORSO)->exists();
    }

    /** Senza più bonifici in corso la distinta è finita. */
    public function chiudiSeFinita(string $data): void
    {
        if ($this->eseguita_il === null && $this->bonifici()->where('esito', Bonifico::ESITO_IN_CORSO)->doesntExist()) {
            $this->update(['eseguita_il' => $data]);
        }
    }
}
