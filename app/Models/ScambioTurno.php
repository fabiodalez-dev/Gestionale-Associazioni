<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un volontario cerca chi prenda il suo turno, da solo o in cambio di un altro.
 * L'assegnazione resta confermata a suo nome finché il passaggio non è fatto.
 */
class ScambioTurno extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const PERIMETRO_TRAMITE = 'assegnazione';

    public const CERCA = 'cerca';

    /** Un altro volontario offre in cambio un suo turno: risponde chi cerca. */
    public const PROPOSTO = 'proposto';

    /** Il sostituto c'è, manca l'ok dell'organizzazione. */
    public const DA_APPROVARE = 'da_approvare';

    public const FATTO = 'fatto';

    public const ANNULLATO = 'annullato';

    public const RIFIUTATO = 'rifiutato';

    protected $table = 'scambi_turno';

    protected $attributes = ['stato' => self::CERCA, 'aperto' => true];

    protected $fillable = ['associazione_id', 'assegnazione_id', 'sostituto_id', 'con_assegnazione_id', 'stato', 'aperto'];

    protected function casts(): array
    {
        return ['aperto' => 'boolean'];
    }

    /** L'assegnazione non c'è più: la sua richiesta si chiude, chi la offriva in cambio la perde. */
    public static function interrompi(TurnoAssegnazione $assegnazione): void
    {
        $aperti = fn (): Builder => self::query()->withoutGlobalScopes()->where('associazione_id', $assegnazione->associazione_id)->where('aperto', true);
        $aperti()->where('assegnazione_id', $assegnazione->id)->get()->each->chiudi(self::ANNULLATO);
        $aperti()->where('con_assegnazione_id', $assegnazione->id)->get()->each->riapri();
    }

    public function chiudi(string $stato): void
    {
        $this->update(['stato' => $stato, 'aperto' => null]);
    }

    /** Di nuovo in cerca, senza il sostituto di prima. */
    public function riapri(): void
    {
        $this->update(['stato' => self::CERCA, 'sostituto_id' => null, 'con_assegnazione_id' => null]);
    }

    /**
     * @return BelongsTo<TurnoAssegnazione, $this>
     */
    public function assegnazione(): BelongsTo
    {
        return $this->belongsTo(TurnoAssegnazione::class, 'assegnazione_id');
    }

    /**
     * @return BelongsTo<TurnoAssegnazione, $this>
     */
    public function inCambio(): BelongsTo
    {
        return $this->belongsTo(TurnoAssegnazione::class, 'con_assegnazione_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function sostituto(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'sostituto_id');
    }
}
