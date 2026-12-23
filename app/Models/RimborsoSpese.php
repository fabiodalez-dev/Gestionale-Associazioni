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
 * Richiesta di rimborso di un volontario (art. 17 D.Lgs. 117/2017): solo spese
 * sostenute davvero, con documento o, entro i limiti di legge, con
 * autocertificazione. Mai a forfait.
 */
class RimborsoSpese extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Autocertificazione: massimi per giorno e per mese (art. 17 comma 4). */
    public const LIMITE_GIORNO = 10;

    public const LIMITE_MESE = 150;

    public const STATO_RICHIESTO = 'richiesto';

    public const STATO_APPROVATO = 'approvato';

    public const STATO_RIFIUTATO = 'rifiutato';

    public const STATO_PAGATO = 'pagato';

    public const STATI = [
        self::STATO_RICHIESTO => 'Da approvare',
        self::STATO_APPROVATO => 'Da pagare',
        self::STATO_PAGATO => 'Pagati',
        self::STATO_RIFIUTATO => 'Rifiutati',
    ];

    protected $table = 'rimborsi_spese';

    protected $attributes = [
        'stato' => 'richiesto',
    ];

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'descrizione',
        'voci',
        'totale',
        'stato',
        'motivazione',
        'deciso_da',
        'deciso_il',
        'pagato_il',
    ];

    protected function casts(): array
    {
        return [
            'voci' => 'array',
            'totale' => 'decimal:2',
            'deciso_il' => 'datetime',
            'pagato_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function deciso(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'deciso_da');
    }
}
