<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Domande di iscrizione portate in una riunione del direttivo, con la delibera e il voto comune. */
class SedutaAmmissione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'sedute_ammissione';

    protected $fillable = [
        'associazione_id', 'riunione_id', 'punto_indice', 'delibera_numero', 'delibera_data', 'favorevoli', 'contrari', 'astenuti',
        'genera_tessera', 'genera_quota', 'anno_tesseramento', 'quota_scadenza', 'registrata_da', 'registrata_at',
    ];

    protected function casts(): array
    {
        return [
            'punto_indice' => 'integer',
            'delibera_data' => 'date',
            'favorevoli' => 'integer',
            'contrari' => 'integer',
            'astenuti' => 'integer',
            'genera_tessera' => 'boolean',
            'genera_quota' => 'boolean',
            'anno_tesseramento' => 'integer',
            'quota_scadenza' => 'date',
            'registrata_at' => 'datetime',
        ];
    }

    public function registrata(): bool
    {
        return $this->registrata_at !== null;
    }

    /** Delibera registrata e applicata a tutte le domande. */
    public function completa(): bool
    {
        return $this->registrata() && $this->candidati()->exists() && $this->candidati()->whereNull('conclusa_at')->doesntExist();
    }

    /** @return BelongsTo<Riunione, $this> */
    public function riunione(): BelongsTo
    {
        return $this->belongsTo(Riunione::class, 'riunione_id');
    }

    /** @return BelongsTo<Utente, $this> */
    public function registrataDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrata_da');
    }

    /** @return HasMany<CandidatoSeduta, $this> */
    public function candidati(): HasMany
    {
        return $this->hasMany(CandidatoSeduta::class, 'seduta_id');
    }
}
