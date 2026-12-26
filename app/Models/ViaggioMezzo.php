<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Foglio di viaggio di un mezzo: chi guida, partenza e rientro, chilometri.
 * Date e ore sono quelle italiane scritte nel modulo.
 */
class ViaggioMezzo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'viaggi_mezzo';

    protected $fillable = [
        'associazione_id', 'attrezzatura_id', 'socio_id', 'autista', 'progetto_id', 'motivo', 'partito_il', 'km_prima', 'km_partenza', 'rientrato_il', 'km_rientro',
    ];

    /** Chi guida resta solo nel foglio: così si può togliere davvero. */
    protected array $activityLogExcept = ['socio_id', 'autista', 'motivo'];

    protected function casts(): array
    {
        return [
            'partito_il' => 'datetime',
            'km_prima' => 'integer',
            'km_partenza' => 'integer',
            'rientrato_il' => 'datetime',
            'km_rientro' => 'integer',
        ];
    }

    /** Nome di chi guida, come lo può leggere chi guarda. */
    public function nomeAutista(): string
    {
        if ($this->socio_id !== null) {
            // Lo scope per sede nasconde i soci delle altre sedi
            return $this->socio->nome_completo ?? 'Socio di un\'altra sede';
        }

        return $this->autista ?? 'Nome non più disponibile';
    }

    /** Ultimi chilometri scritti nel foglio. */
    public function ultimiKm(): int
    {
        return $this->km_rientro ?? $this->km_partenza;
    }

    /** Toglie chi guidava e il motivo, che può contenere nomi. */
    public function riduci(): void
    {
        $this->update(['socio_id' => null, 'autista' => null, 'motivo' => null]);
    }

    /**
     * @return BelongsTo<Attrezzatura, $this>
     */
    public function attrezzatura(): BelongsTo
    {
        return $this->belongsTo(Attrezzatura::class, 'attrezzatura_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Progetto, $this>
     */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }
}
