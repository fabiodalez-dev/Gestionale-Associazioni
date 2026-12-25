<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Denaro da restituire a chi aveva pagato un evento annullato, o ha rinunciato
 * a uno rinviato. Uno per versamento: acconto e saldo si rimborsano a parte,
 * ognuno dal metodo con cui è stato pagato.
 */
class RimborsoPrenotazione extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSede;

    /** Sede vuota = evento di tutta l'associazione. */
    public const SEDE_FACOLTATIVA = true;

    public const DA_FARE = 'da_fare';

    public const FATTO = 'fatto';

    public const NON_DOVUTO = 'non_dovuto';

    public const STATI = [self::DA_FARE => 'Da fare', self::FATTO => 'Fatto', self::NON_DOVUTO => 'Non dovuto'];

    /** Accettato dal gateway, non ancora concluso. */
    public const ONLINE_IN_CORSO = 'in_corso';

    /** Chiesto al gateway, ma non si sa com'è finito: non si ripete da solo. */
    public const ONLINE_VERIFICA = 'verifica';

    public const ONLINE_RIFIUTATO = 'rifiutato';

    /** Il gateway ha restituito il denaro, manca la scrittura in prima nota. */
    public const ONLINE_RESTITUITO = 'restituito';

    /** Stati in cui una richiesta è aperta: si rilegge, e il rimborso non si chiude come non dovuto. */
    public const ONLINE_APERTI = [self::ONLINE_IN_CORSO, self::ONLINE_VERIFICA, self::ONLINE_RESTITUITO];

    /** Una richiesta appena partita può ancora concludersi. */
    private const MINUTI_ATTESA = 10;

    /** Come si restituisce il denaro. */
    public const METODI = [
        'bonifico' => 'Bonifico',
        'contanti' => 'Contanti',
        'carta' => 'Carta, dal POS',
        'stripe' => 'Stripe',
        'paypal' => 'PayPal',
        'satispay' => 'Satispay',
    ];

    protected $table = 'rimborsi_prenotazioni';

    protected $attributes = ['stato' => self::DA_FARE];

    protected $fillable = [
        'associazione_id', 'sede_id', 'evento_id', 'prenotazione_id', 'pagamento_prenotazione_id', 'versamento_id',
        'importo', 'motivo', 'stato', 'metodo', 'rimborsato_il', 'nota', 'chiuso_da', 'chiuso_at',
        'online_stato', 'online_id', 'online_chiave', 'online_avviato_at', 'online_illeggibile_dal', 'online_messaggio',
    ];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2', 'rimborsato_il' => 'date', 'chiuso_at' => 'datetime', 'online_avviato_at' => 'datetime', 'online_illeggibile_dal' => 'datetime'];
    }

    /** @return BelongsTo<Evento, $this> */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class)->withTrashed();
    }

    /** @return BelongsTo<Prenotazione, $this> */
    public function prenotazione(): BelongsTo
    {
        return $this->belongsTo(Prenotazione::class);
    }

    /** @return BelongsTo<PagamentoPrenotazione, $this> */
    public function pagamento(): BelongsTo
    {
        return $this->belongsTo(PagamentoPrenotazione::class, 'pagamento_prenotazione_id');
    }

    /** @return BelongsTo<Utente, $this> */
    public function chiusoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'chiuso_da');
    }

    /** @param Builder<self> $query */
    public function scopeDaFare(Builder $query): void
    {
        $query->where('stato', self::DA_FARE);
    }

    /** Il versamento da restituire: l'acconto, il saldo o la prenotazione pagata in una volta. */
    public function versamento(): PagamentoPrenotazione|Prenotazione|null
    {
        return $this->pagamento_prenotazione_id !== null ? $this->pagamento : $this->prenotazione;
    }

    public function pagatoIl(): ?CarbonInterface
    {
        $versamento = $this->versamento();

        return $versamento instanceof PagamentoPrenotazione ? $versamento->pagato_at : $versamento?->pagata_at;
    }

    /** Il gateway con cui era stato pagato, se si può restituire da lì. */
    public function gatewayOnline(): ?string
    {
        $versamento = $this->versamento();

        return in_array($versamento?->gateway, ['stripe', 'paypal', 'satispay'], true) && filled($versamento->gateway_transaction_id) ? $versamento->gateway : null;
    }

    /** Mai chiesto online, o rifiutato: si può chiedere. */
    public function rimborsabileOnline(): bool
    {
        return $this->stato === self::DA_FARE && in_array($this->online_stato, [null, self::ONLINE_RIFIUTATO], true) && $this->gatewayOnline() !== null;
    }

    /** Il gateway ci sta lavorando: chiuderlo a mano adesso rischia di restituire due volte. */
    public function inMano(): bool
    {
        return in_array($this->online_stato, [self::ONLINE_IN_CORSO, self::ONLINE_RESTITUITO], true)
            || ($this->online_stato === self::ONLINE_VERIFICA && $this->online_avviato_at?->gt(now()->subMinutes(self::MINUTI_ATTESA)) === true);
    }

    /** Restituito davvero: la somma non conta più fra gli incassi. */
    public static function fatto(string $versamentoId): bool
    {
        return self::allTenants()->where('versamento_id', $versamentoId)->where('stato', self::FATTO)->exists();
    }
}
