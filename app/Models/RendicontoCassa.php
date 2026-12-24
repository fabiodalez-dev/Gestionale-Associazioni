<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Dati del rendiconto per cassa di un anno che la prima nota non contiene:
 * saldi di cassa e banca al 31 dicembre e annotazioni. Gli importi delle
 * voci si calcolano ogni volta dai movimenti (RendicontoPerCassa).
 */
class RendicontoCassa extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'rendiconti_cassa';

    protected $fillable = [
        'associazione_id',
        'anno',
        'saldo_cassa',
        'saldo_banca',
        'annotazioni',
        'totale_attivo',
        'dipendenti_medi',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'saldo_cassa' => 'decimal:2',
            'saldo_banca' => 'decimal:2',
            'totale_attivo' => 'decimal:2',
            'dipendenti_medi' => 'decimal:2',
        ];
    }
}
