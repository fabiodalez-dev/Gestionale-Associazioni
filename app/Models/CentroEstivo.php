<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Centro estivo (#112, parte della #83): uno o più periodi (di solito
 * settimane) con date, posti e prezzo, servizi opzionali con prezzo proprio
 * e le iscrizioni dei soci.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $nome
 * @property int $anno
 * @property string|null $descrizione
 * @property bool $attivo
 */
class CentroEstivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'centri_estivi';

    protected $fillable = [
        'associazione_id',
        'nome',
        'anno',
        'descrizione',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'attivo' => 'boolean',
        ];
    }

    /**
     * @return HasMany<PeriodoCentroEstivo, $this>
     */
    public function periodi(): HasMany
    {
        return $this->hasMany(PeriodoCentroEstivo::class, 'centro_estivo_id')
            ->orderBy('data_inizio')
            ->orderBy('nome');
    }

    /**
     * @return HasMany<ServizioCentroEstivo, $this>
     */
    public function servizi(): HasMany
    {
        return $this->hasMany(ServizioCentroEstivo::class, 'centro_estivo_id')->orderBy('nome');
    }

    /**
     * @return HasMany<IscrizioneCentroEstivo, $this>
     */
    public function iscrizioni(): HasMany
    {
        return $this->hasMany(IscrizioneCentroEstivo::class, 'centro_estivo_id');
    }
}
