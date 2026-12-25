<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Richiesta di un socio di vedere un libro sociale. La segreteria fissa un
 * appuntamento, dà una copia a tempo di un verbale o risponde di no.
 */
class RichiestaConsultazione extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Contiene i dati degli altri soci: si guarda solo in sede, mai in copia. */
    public const LIBRO_SOCI = 'soci';

    public const LIBRI = [
        self::LIBRO_SOCI => 'Libro dei soci',
        'assemblee' => 'Verbali delle assemblee',
        'direttivo' => 'Verbali dell\'organo di amministrazione',
        'altri_organi' => 'Verbali degli altri organi',
    ];

    public const ESITO_APPUNTAMENTO = 'appuntamento';

    public const ESITO_COPIA = 'copia';

    public const ESITO_RESPINTA = 'respinta';

    public const ESITI = [
        self::ESITO_APPUNTAMENTO => 'Appuntamento',
        self::ESITO_COPIA => 'Copia a tempo',
        self::ESITO_RESPINTA => 'Respinta',
    ];

    protected $table = 'richieste_consultazione';

    protected $fillable = [
        'associazione_id', 'socio_id', 'account_id', 'da_tutore', 'richiedente', 'libro', 'dettagli', 'entro_il',
        'esito', 'risposta', 'appuntamento_il', 'verbale_id', 'copia_scade_il', 'chiusa_il', 'gestita_da',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['dettagli', 'risposta'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean', 'entro_il' => 'date', 'appuntamento_il' => 'datetime', 'copia_scade_il' => 'datetime', 'chiusa_il' => 'datetime'];
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Verbale, $this> */
    public function verbale(): BelongsTo
    {
        return $this->belongsTo(Verbale::class);
    }

    /** @return BelongsTo<Utente, $this> */
    public function gestitaDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'gestita_da');
    }

    /**
     * Verbali tra cui scegliere la copia: approvati e dell'organo chiesto.
     *
     * @return Builder<Verbale>
     */
    public function verbaliPossibili(): Builder
    {
        $tipi = ['assemblee' => Verbale::ASSEMBLEE, 'direttivo' => ['Consiglio Direttivo'], self::LIBRO_SOCI => []];
        $query = Verbale::allTenants()->where('associazione_id', $this->associazione_id)->where('approvato', true);

        return isset($tipi[$this->libro])
            ? $query->whereIn('tipo_riunione', $tipi[$this->libro])
            : $query->whereNotIn('tipo_riunione', [...$tipi['assemblee'], ...$tipi['direttivo']]);
    }

    /**
     * La copia si apre finché non scade e solo se chi l'ha chiesta è ancora
     * socio: per un minorenne, se la tutela vale ancora. Il link spedito a un
     * account si chiude con l'account; il socio la ritrova nell'area soci.
     */
    public function copiaAperta(bool $nellAreaSoci = false): bool
    {
        $socio = $this->socio()->withoutGlobalScopes()->first();

        return $this->esito === self::ESITO_COPIA
            && $this->copia_scade_il?->isFuture() === true
            && $socio !== null && $socio->partecipaAllaVitaSociale()
            && (($nellAreaSoci && ! $this->da_tutore)
                || ($this->account_id === null ? ! $this->da_tutore : $this->accountAncoraValido($socio)))
            && $this->verbaliPossibili()->whereKey($this->verbale_id)->exists();
    }

    private function accountAncoraValido(Socio $socio): bool
    {
        $account = $this->account()->withoutGlobalScope('associazione')->first();

        return $account !== null && $account->isAttivo()
            && ($account->socio_id === $socio->id || Tutela::attivePer($account)->where('socio_id', $socio->id)->exists());
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereNull('chiusa_il')
            ->whereDate('entro_il', '>=', $dal->format('Y-m-d'))->whereDate('entro_il', '<=', $al->format('Y-m-d'))
            ->get()->map(fn (self $r): array => [
                'titolo' => 'Rispondere a una richiesta di consultazione',
                'dettaglio' => (self::LIBRI[$r->libro] ?? $r->libro).' — '.$r->richiedente,
                'data' => $r->entro_il,
                'url' => route('consultazioni.show', $r),
            ])->values()->all();
    }
}
