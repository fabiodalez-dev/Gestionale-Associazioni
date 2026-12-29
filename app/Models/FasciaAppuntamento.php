<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quando riceve la segreteria: un giorno della settimana, da un'ora a un'altra, in una sede o per tutti. */
class FasciaAppuntamento extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Come dayOfWeekIso. */
    public const GIORNI = [1 => 'lunedì', 2 => 'martedì', 3 => 'mercoledì', 4 => 'giovedì', 5 => 'venerdì', 6 => 'sabato', 7 => 'domenica'];

    protected $table = 'fasce_appuntamento';

    protected $fillable = ['associazione_id', 'sede_id', 'giorno', 'dalle', 'alle', 'durata'];

    protected function casts(): array
    {
        return ['giorno' => 'integer', 'durata' => 'integer'];
    }

    /** @return BelongsTo<Sede, $this> */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class);
    }

    /** @api usato dalle viste e dal registro attività */
    public function getNomeAttribute(): string
    {
        return self::GIORNI[$this->giorno].' '.$this->dalle.'–'.$this->alle;
    }
}
