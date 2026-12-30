<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ChiestaDaUnSocio;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Appuntamento di un socio con la segreteria. Inizio e fine sono ore italiane, senza fuso. */
class Appuntamento extends Model
{
    use BelongsToAssociazione;
    use ChiestaDaUnSocio;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    protected $table = 'appuntamenti';

    protected $attributes = ['da_tutore' => false];

    protected $fillable = [
        'associazione_id', 'sede_id', 'socio_id', 'account_id', 'da_tutore', 'inizio', 'fine', 'motivo', 'disdetto_il', 'messaggio', 'promemoria_il',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['motivo', 'messaggio', 'promemoria_il'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean', 'inizio' => 'datetime', 'fine' => 'datetime', 'disdetto_il' => 'datetime', 'promemoria_il' => 'datetime'];
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /** @return BelongsTo<Sede, $this> */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class);
    }

    /**
     * Quelli ancora da fare.
     *
     * @param  Builder<Appuntamento>  $query
     * @return Builder<Appuntamento>
     */
    public function scopeFuturi(Builder $query): Builder
    {
        return $query->whereNull('disdetto_il')->where('inizio', '>', OraItaliana::adesso()->toDateTimeString());
    }

    /**
     * Quelli di oggi non ancora finiti: l'avviso si spegne quando l'agenda è conclusa.
     *
     * @param  Builder<Appuntamento>  $query
     * @return Builder<Appuntamento>
     */
    public function scopeDiOggi(Builder $query): Builder
    {
        $adesso = OraItaliana::adesso();

        return $query->whereNull('disdetto_il')->where('fine', '>', $adesso->toDateTimeString())->where('inizio', '<=', $adesso->endOfDay()->toDateTimeString());
    }

    /** «martedì 2 marzo alle 9:30», nella lingua della pagina. */
    public function quando(): string
    {
        return $this->inizio->locale(app()->getLocale())->isoFormat('dddd D MMMM, H:mm');
    }
}
