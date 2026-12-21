<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Movimento di un carnet (modalità ASD/SSD, issue #83): registro in sola
 * aggiunta. Uno scalo sbagliato non si cancella, si storna (storno_di_id,
 * unico: una volta sola). chiave_scalo, unica, impedisce nel database due
 * scali della stessa lezione o presenza per lo stesso socio; lo storno la
 * libera.
 */
class CarnetMovimento extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    /** Scope di sede attraverso il carnet (e quindi il socio). */
    public const PERIMETRO_TRAMITE = 'carnet';

    public const TIPO_SCALO = 'scalo';

    public const TIPO_RICARICA = 'ricarica';

    public const TIPO_STORNO = 'storno';

    public const TIPO_RETTIFICA = 'rettifica';

    /** @var array<string, string> */
    public const TIPI = [
        self::TIPO_SCALO => 'Ingresso',
        self::TIPO_RICARICA => 'Ricarica',
        self::TIPO_STORNO => 'Storno',
        self::TIPO_RETTIFICA => 'Rettifica',
    ];

    protected $table = 'carnet_movimenti';

    protected $fillable = [
        'associazione_id',
        'carnet_id',
        'tipo',
        'quantita',
        'evento_id',
        'presenza_sede_id',
        'storno_di_id',
        // Freno al doppio scalo: unica, vuota dopo lo storno (vedi CarnetService)
        'chiave_scalo',
        'registrato_da',
        'nota',
    ];

    protected function casts(): array
    {
        return [
            'quantita' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Carnet, $this>
     */
    public function carnet(): BelongsTo
    {
        return $this->belongsTo(Carnet::class, 'carnet_id');
    }

    /**
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function operatore(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrato_da');
    }

    /**
     * Storno di questo movimento, se c'è.
     *
     * @return HasOne<CarnetMovimento, $this>
     */
    public function storno(): HasOne
    {
        return $this->hasOne(CarnetMovimento::class, 'storno_di_id');
    }

    public function etichettaTipo(): string
    {
        return self::TIPI[$this->tipo] ?? (string) $this->tipo;
    }
}
