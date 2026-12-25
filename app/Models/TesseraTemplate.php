<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class TesseraTemplate extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use InteractsWithMedia;

    /** Immagini di sfondo della tessera disegnata: disco privato, solo JPEG ricodificati. */
    public const COLLEZIONE_SFONDI = 'sfondi_tessera';

    protected $table = 'tessera_templates';

    protected $fillable = [
        'associazione_id',
        'tipo_socio_id',
        'titolo',
        'contenuto',
        'attivo',
        'disegno',
        'disegno_bozza',
        'disegno_versione',
    ];

    /**
     * Nel registro resta che il disegno è cambiato (disegno_versione), non
     * tutto il suo contenuto.
     *
     * @var list<string>
     */
    protected array $activityLogExcept = ['disegno', 'disegno_bozza'];

    protected function casts(): array
    {
        return [
            'attivo' => 'boolean',
            'disegno' => 'array',
            'disegno_bozza' => 'array',
            'disegno_versione' => 'integer',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE_SFONDI)
            ->useDisk('media_private')
            ->acceptsMimeTypes(['image/jpeg']);
    }

    /** Smette di usare il disegno, che resta come bozza. */
    public function togliDisegno(): void
    {
        if ($this->disegno !== null) {
            $this->update(['disegno' => null, 'disegno_bozza' => $this->disegno_bozza ?? $this->disegno, 'disegno_versione' => $this->disegno_versione + 1]);
        }
    }

    /**
     * @return BelongsTo<TipoSocio, $this>
     */
    public function tipoSocio(): BelongsTo
    {
        return $this->belongsTo(TipoSocio::class, 'tipo_socio_id');
    }
}
