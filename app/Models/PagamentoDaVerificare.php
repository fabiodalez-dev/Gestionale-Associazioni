<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Secondo incasso su una quota già pagata (issue #62): un pagamento online
 * arrivato dopo quello registrato in sede, oppure un pagamento manuale
 * registrato comunque dall'operatore. La quota non cambia e non si emette
 * una seconda ricevuta; il record resta "da verificare" finché qualcuno non
 * decide se rimborsarlo (a mano, fuori dal gestionale), tenerlo come credito
 * o archiviarlo.
 *
 * Idempotenza: unique su gateway + transaction_id, così il replay dello
 * stesso webhook non crea un secondo record.
 *
 * Perimetro per sede: come le quote, un operatore limitato alle sedi vede
 * (e risolve) solo i pagamenti dei soci delle sue sedi. Le relazioni con
 * socio e quota non tolgono gli scope globali, altrimenti il whereHas del
 * perimetro non filtrerebbe più per sede.
 */
class PagamentoDaVerificare extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_DA_VERIFICARE = 'da_verificare';

    public const STATO_RIMBORSATO = 'rimborsato';

    /** Inizio della nota di un acconto o saldo pagato due volte. */
    public const DI_PRENOTAZIONE = 'Pagato due volte:';

    /** Inizio della nota di un pagamento arrivato su una prenotazione scaduta, senza più posti. */
    public const IN_RITARDO = 'Arrivato dopo la scadenza:';

    /** Inizio della nota di un pagamento online arrivato su una quota annullata. */
    public const SU_ANNULLATA = 'Arrivato su una quota annullata:';

    /** Inizio della nota di un pagamento unico, o di una sua parte. */
    public const DI_PAGAMENTO_UNICO = 'Pagamento unico';

    public const STATO_CREDITO = 'credito';

    public const STATO_ARCHIVIATO = 'archiviato';

    /** Esiti ammessi dalla risoluzione, con etichetta. */
    public const ESITI = [
        self::STATO_RIMBORSATO => 'Rimborsato',
        self::STATO_CREDITO => 'Tenuto come credito',
        self::STATO_ARCHIVIATO => 'Archiviato',
    ];

    protected $table = 'pagamenti_da_verificare';

    protected $fillable = [
        'associazione_id',
        'quota_id',
        'socio_id',
        'gateway',
        'transaction_id',
        'importo',
        'ricevuto_il',
        'stato',
        'nota',
        'registrato_da',
        'risolto_da',
        'risolto_il',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
            'ricevuto_il' => 'datetime',
            'risolto_il' => 'datetime',
        ];
    }

    /** @return BelongsTo<Quota, $this> */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class);
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class)->withTrashed();
    }

    /** @return BelongsTo<Utente, $this> */
    public function risoltoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'risolto_da');
    }

    /** @param Builder<PagamentoDaVerificare> $query */
    public function scopeDaVerificare(Builder $query): void
    {
        $query->where('stato', self::STATO_DA_VERIFICARE);
    }

    public function isDaVerificare(): bool
    {
        return $this->stato === self::STATO_DA_VERIFICARE;
    }

    /** Un pagamento unico intero, arrivato due volte o non più presente. */
    public function diPagamentoUnico(): bool
    {
        return $this->quota_id === null && str_starts_with((string) $this->nota, self::DI_PAGAMENTO_UNICO);
    }

    /** Una prenotazione, o il suo acconto o saldo, non una quota. */
    public function diPrenotazione(): bool
    {
        return $this->quota_id === null && (str_starts_with((string) $this->nota, self::DI_PRENOTAZIONE) || $this->inRitardo());
    }

    /**
     * I pagamenti online arrivati in ritardo su queste prenotazioni e non ancora
     * chiusi, per codice: chi sta per registrarne uno a mano deve saperlo.
     *
     * @param  Collection<int, Prenotazione>  $prenotazioni
     * @return Collection<string, self>
     */
    public static function inRitardoPer(Collection $prenotazioni): Collection
    {
        $inizi = $prenotazioni->where('stato', Prenotazione::STATO_SCADUTA)->mapWithKeys(fn (Prenotazione $p): array => [$p->codice => self::IN_RITARDO." prenotazione {$p->codice},"]);
        if ($inizi->isEmpty()) {
            return new Collection;
        }
        $pagamenti = self::query()->daVerificare()->whereNull('quota_id')
            ->where(fn (Builder $q) => $inizi->each(fn (string $inizio) => $q->orWhere('nota', 'like', $inizio.'%')))->get();

        return $inizi->map(fn (string $inizio): ?self => $pagamenti->first(fn (self $p): bool => str_starts_with((string) $p->nota, $inizio)))->filter();
    }

    /** L'unico incasso di una quota annullata: non è un doppione, nemmeno se poi la si ripristina. */
    public function suAnnullata(): bool
    {
        return str_starts_with((string) $this->nota, self::SU_ANNULLATA);
    }

    /** L'unico incasso di una prenotazione scaduta: non è un doppione. */
    public function inRitardo(): bool
    {
        return $this->quota_id === null && str_starts_with((string) $this->nota, self::IN_RITARDO);
    }
}
