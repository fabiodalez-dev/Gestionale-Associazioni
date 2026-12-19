<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Servizio opzionale di un centro estivo (#112): pre-scuola, post-scuola,
 * mensa, trasporto… Il prezzo vale per ogni periodo scelto (per_periodo)
 * oppure una volta sola per l'iscrizione.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $centro_estivo_id
 * @property string $nome
 * @property string|null $descrizione
 * @property string $prezzo
 * @property bool $per_periodo
 */
class ServizioCentroEstivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'centri_estivi_servizi';

    protected $fillable = [
        'associazione_id',
        'centro_estivo_id',
        'nome',
        'descrizione',
        'prezzo',
        'per_periodo',
    ];

    protected function casts(): array
    {
        return [
            'prezzo' => 'decimal:2',
            'per_periodo' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<CentroEstivo, $this>
     */
    public function centroEstivo(): BelongsTo
    {
        return $this->belongsTo(CentroEstivo::class, 'centro_estivo_id');
    }

    /**
     * @return BelongsToMany<IscrizioneCentroEstivo, $this, IscrizioneCentroEstivoServizio>
     */
    public function iscrizioni(): BelongsToMany
    {
        return $this->belongsToMany(IscrizioneCentroEstivo::class, 'iscrizioni_centri_estivi_servizi', 'servizio_id', 'iscrizione_id')
            ->using(IscrizioneCentroEstivoServizio::class);
    }
}
