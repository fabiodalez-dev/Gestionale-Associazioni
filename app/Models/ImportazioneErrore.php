<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un errore di una riga di un import (#55). colonna è il campo con il
 * problema (null per un errore dell'intera riga, come "socio non
 * trovato"); dati è la riga grezza del file, nell'ordine delle colonne.
 * Il tenant è quello dell'importazione.
 *
 * @property int $riga
 * @property string|null $colonna
 * @property string $motivo
 * @property string|null $valore
 * @property list<mixed>|null $dati
 */
class ImportazioneErrore extends Model
{
    public $timestamps = false;

    protected $table = 'importazioni_errori';

    protected $fillable = [
        'importazione_id',
        'riga',
        'colonna',
        'motivo',
        'valore',
        'dati',
    ];

    protected function casts(): array
    {
        return [
            'riga' => 'integer',
            'dati' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Importazione, $this>
     */
    public function importazione(): BelongsTo
    {
        return $this->belongsTo(Importazione::class);
    }
}
