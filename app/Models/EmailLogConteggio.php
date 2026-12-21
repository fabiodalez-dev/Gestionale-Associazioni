<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Model;

/**
 * Totali mensili delle email di email_log ormai cancellate da log:pulisci
 * (#70): solo associazione, mese ('YYYY-MM'), esito e conteggio, senza
 * destinatari né contenuti.
 *
 * @property int $id
 * @property string $associazione_id
 * @property string $mese
 * @property string $status
 * @property int $totale
 */
class EmailLogConteggio extends Model
{
    use BelongsToAssociazione;

    protected $table = 'email_log_conteggi';

    public $timestamps = false;

    protected $fillable = [
        'associazione_id',
        'mese',
        'status',
        'totale',
    ];

    protected function casts(): array
    {
        return [
            'totale' => 'integer',
        ];
    }
}
