<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Richiesta di una persona sui suoi dati (artt. 15-22 GDPR). Si risponde
 * entro un mese, prorogabile di due avvisando entro il primo (art. 12.3).
 */
class RichiestaInteressato extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPI = [
        'accesso' => 'Accesso o copia dei dati',
        'rettifica' => 'Correzione',
        'cancellazione' => 'Cancellazione',
        'limitazione' => 'Limitazione del trattamento',
        'portabilita' => 'Portabilità',
        'opposizione' => 'Opposizione',
        'altro' => 'Altro',
    ];

    public const ESITI = ['accolta' => 'Accolta', 'in_parte' => 'Accolta in parte', 'respinta' => 'Respinta'];

    private const MESI = 1;

    private const MESI_CON_PROROGA = 3;

    protected $table = 'richieste_interessati';

    protected $fillable = [
        'associazione_id', 'socio_id', 'tipo', 'richiedente', 'contatto', 'dettagli', 'ricevuta_il',
        'prorogata_il', 'proroga_motivo', 'chiusa_il', 'esito', 'risposta', 'limitazione_finita_il',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['contatto', 'dettagli', 'risposta'];

    protected function casts(): array
    {
        return ['ricevuta_il' => 'date', 'prorogata_il' => 'date', 'chiusa_il' => 'date', 'limitazione_finita_il' => 'date'];
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAperte(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('chiusa_il'));
    }

    /** Entro quando rispondere, o avvisare della proroga. */
    public static function primoTermine(\DateTimeInterface $ricevuta): CarbonImmutable
    {
        return CarbonImmutable::instance($ricevuta)->startOfDay()->addMonthsNoOverflow(self::MESI);
    }

    public function termine(): CarbonImmutable
    {
        return $this->prorogata_il === null
            ? self::primoTermine($this->ricevuta_il)
            : CarbonImmutable::instance($this->ricevuta_il)->startOfDay()->addMonthsNoOverflow(self::MESI_CON_PROROGA);
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->aperte()->get()
            ->filter(fn (self $r): bool => $r->termine()->betweenIncluded(CarbonImmutable::instance($dal)->startOfDay(), CarbonImmutable::instance($al)->endOfDay()))
            ->map(fn (self $r): array => ['titolo' => 'Rispondere a una richiesta sui dati personali', 'dettaglio' => self::TIPI[$r->tipo] ?? $r->tipo, 'data' => $r->termine(), 'url' => route('privacy-registri.richieste.edit', $r)])
            ->values()->all();
    }
}
