<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;

/**
 * Documento registrato nel protocollo. Il numero riparte ogni anno e una
 * registrazione non si elimina: si annulla, e il numero resta.
 */
class RegistrazioneProtocollo extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const VERSI = ['entrata' => 'Entrata', 'uscita' => 'Uscita'];

    public const MEZZI = ['pec' => 'PEC', 'email' => 'Email', 'posta' => 'Posta', 'raccomandata' => 'Raccomandata', 'mano' => 'A mano', 'portale' => 'Portale online'];

    protected $table = 'protocollo';

    protected $fillable = [
        'associazione_id',
        'anno',
        'numero',
        'verso',
        'mezzo',
        'data',
        'corrispondente',
        'oggetto',
        'riferimento',
        'annullata_il',
        'motivo_annullo',
        'registrata_da',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'numero' => 'integer',
            'data' => 'date',
            'annullata_il' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function registrata(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrata_da');
    }

    public function getNumeroCompletoAttribute(): string
    {
        return sprintf('%04d/%d', $this->numero, $this->anno);
    }
}
