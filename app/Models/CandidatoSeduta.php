<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una domanda di iscrizione in una seduta di ammissione. Nome e motivo del
 * rifiuto si leggono dalla domanda, così seguono le regole di conservazione.
 */
class CandidatoSeduta extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const AMMESSO = 'ammesso';

    public const RESPINTO = 'respinto';

    public const RINVIATO = 'rinviato';

    public const ESITI = [self::AMMESSO => 'Ammesso', self::RESPINTO => 'Respinto', self::RINVIATO => 'Rinviato'];

    protected $table = 'candidati_seduta';

    protected $fillable = [
        'associazione_id', 'seduta_id', 'richiesta_id', 'esito', 'motivo', 'tipo_socio', 'favorevoli', 'contrari', 'astenuti', 'conclusa_at', 'errore', 'conserva_scheda',
    ];

    protected function casts(): array
    {
        return [
            'favorevoli' => 'integer',
            'contrari' => 'integer',
            'astenuti' => 'integer',
            'conclusa_at' => 'datetime',
            'conserva_scheda' => 'boolean',
        ];
    }

    /**
     * Esito registrato ma non ancora applicato alla domanda.
     *
     * @param  Builder<CandidatoSeduta>  $query
     * @return Builder<CandidatoSeduta>
     */
    public function scopeDaApplicare(Builder $query): Builder
    {
        return $query->whereNotNull('esito')->whereNull('conclusa_at');
    }

    /**
     * Voto sul candidato: il suo, o quello comune. Chi è rinviato non si vota.
     *
     * @return array{favorevoli: int, contrari: int, astenuti: int}|null
     */
    public function voti(SedutaAmmissione $seduta): ?array
    {
        $fonte = $this->favorevoli !== null ? $this : ($this->esito === self::RINVIATO ? null : $seduta);

        return $fonte?->favorevoli === null ? null : ['favorevoli' => (int) $fonte->favorevoli, 'contrari' => (int) $fonte->contrari, 'astenuti' => (int) $fonte->astenuti];
    }

    /** Decisione arrivata davvero alla domanda: solo allora il numero socio e il motivo valgono. */
    public function applicato(string $esito): bool
    {
        return $this->esito === $esito && $this->conclusa_at !== null;
    }

    /**
     * Toglie motivo ed errore quando i dati delle domande si cancellano.
     *
     * @param  Builder<RichiestaIscrizione>  $richieste
     */
    public static function svuota(Builder $richieste): void
    {
        self::query()->withoutGlobalScopes()->whereIn('richiesta_id', $richieste->select('id'))->toBase()->update(['motivo' => null, 'errore' => null]);
    }

    /** @return BelongsTo<SedutaAmmissione, $this> */
    public function seduta(): BelongsTo
    {
        return $this->belongsTo(SedutaAmmissione::class, 'seduta_id');
    }

    /** @return BelongsTo<RichiestaIscrizione, $this> */
    public function richiesta(): BelongsTo
    {
        return $this->belongsTo(RichiestaIscrizione::class, 'richiesta_id');
    }
}
