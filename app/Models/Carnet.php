<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Carnet di ingressi a scalare del socio (issue #102, parte della #83):
 * corsi e palestre vendono 10 o 20 ingressi che si scalano a ogni presenza.
 * Vale per gli eventi che richiedono un carnet, fino alla scadenza se
 * indicata e, se ha una serie, solo per gli eventi di quella serie.
 *
 * ingressi_usati è il contatore scalato al check-in (CarnetCheckinService,
 * sotto lock); le righe di carnet_ingressi sono il registro degli ingressi.
 * Alla creazione si possono indicare ingressi già usati (carnet cartaceo
 * portato nel gestionale).
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $socio_id
 * @property int $ingressi_totali
 * @property int $ingressi_usati
 * @property Carbon|null $data_scadenza
 * @property string|null $serie_id
 * @property string|null $note
 * @property string|null $creato_da
 */
class Carnet extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    /** Ingressi rimasti da cui il carnet è "in esaurimento" (scheda socio e bacheca). */
    public const SOGLIA_IN_ESAURIMENTO = 2;

    protected $table = 'carnet';

    /** @var array<string, mixed> */
    protected $attributes = [
        'ingressi_usati' => 0,
    ];

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'ingressi_totali',
        'ingressi_usati',
        'data_scadenza',
        'serie_id',
        'note',
        'creato_da',
    ];

    protected function casts(): array
    {
        return [
            'ingressi_totali' => 'integer',
            'ingressi_usati' => 'integer',
            'data_scadenza' => 'date',
        ];
    }

    public function ingressiRimasti(): int
    {
        return max(0, $this->ingressi_totali - $this->ingressi_usati);
    }

    public function isEsaurito(): bool
    {
        return $this->ingressiRimasti() === 0;
    }

    /** Scaduto: la data di scadenza è passata (vale fino a tutto il giorno indicato). */
    public function isScaduto(): bool
    {
        return $this->data_scadenza !== null && $this->data_scadenza->lt(now()->startOfDay());
    }

    public function isInEsaurimento(): bool
    {
        return ! $this->isScaduto() && $this->ingressiRimasti() <= self::SOGLIA_IN_ESAURIMENTO;
    }

    /** Il carnet vale per l'evento: senza serie vale per tutti, con la serie solo per i suoi eventi. */
    public function valePerEvento(Evento $evento): bool
    {
        return $this->serie_id === null || $this->serie_id === $evento->serie_id;
    }

    /** Utilizzabile ora per l'evento: della serie giusta, non scaduto, con ingressi rimasti. */
    public function isUtilizzabilePer(Evento $evento): bool
    {
        return $this->valePerEvento($evento) && ! $this->isScaduto() && ! $this->isEsaurito();
    }

    /**
     * Carnet in esaurimento: non scaduti, con al massimo SOGLIA_IN_ESAURIMENTO
     * ingressi rimasti (anche esauriti), di soci che non hanno già un altro
     * carnet valido oltre la soglia. Chi ha rinnovato sparisce dalla lista.
     *
     * @param  Builder<Carnet>  $query
     * @return Builder<Carnet>
     */
    public function scopeInEsaurimento(Builder $query): Builder
    {
        $tabella = $query->getModel()->getTable();
        $soglia = self::SOGLIA_IN_ESAURIMENTO;

        return $query
            ->whereRaw("{$tabella}.ingressi_totali - {$tabella}.ingressi_usati <= ?", [$soglia])
            ->where(fn (Builder $q) => $q->whereNull("{$tabella}.data_scadenza")
                ->orWhereDate("{$tabella}.data_scadenza", '>=', now()->toDateString()))
            ->whereNotExists(function (QueryBuilder $altro) use ($tabella, $soglia): void {
                $altro->selectRaw('1')
                    ->from($tabella.' as rinnovo')
                    ->whereColumn('rinnovo.socio_id', "{$tabella}.socio_id")
                    ->whereColumn('rinnovo.id', '!=', "{$tabella}.id")
                    ->whereRaw('rinnovo.ingressi_totali - rinnovo.ingressi_usati > ?', [$soglia])
                    ->where(fn (QueryBuilder $q) => $q->whereNull('rinnovo.data_scadenza')
                        ->orWhereDate('rinnovo.data_scadenza', '>=', now()->toDateString()));
            });
    }

    /**
     * Ordine di scelta al check-in: prima quello che scade prima (i carnet
     * senza scadenza per ultimi), a parità quello legato alla serie, poi il
     * più vecchio.
     *
     * @param  Builder<Carnet>  $query
     * @return Builder<Carnet>
     */
    public function scopeInOrdineDiUtilizzo(Builder $query): Builder
    {
        $tabella = $query->getModel()->getTable();

        return $query
            ->orderByRaw("CASE WHEN {$tabella}.data_scadenza IS NULL THEN 1 ELSE 0 END")
            ->orderBy("{$tabella}.data_scadenza")
            ->orderByRaw("CASE WHEN {$tabella}.serie_id IS NULL THEN 1 ELSE 0 END")
            ->orderBy("{$tabella}.created_at")
            ->orderBy("{$tabella}.id");
    }

    /** Il carnet ha già ingressi registrati al check-in (non si elimina più). */
    public function haIngressiRegistrati(): bool
    {
        return $this->ingressi()->withoutGlobalScopes()->exists();
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return HasMany<CarnetIngresso, $this>
     */
    public function ingressi(): HasMany
    {
        return $this->hasMany(CarnetIngresso::class, 'carnet_id');
    }

    /**
     * Serie di eventi ricorrenti del tenant da proporre nel form, dalla più
     * recente: serie_id → "Titolo (dal … al …)".
     *
     * @return array<string, string>
     */
    public static function serieDisponibili(): array
    {
        return Evento::query()
            ->whereNotNull('serie_id')
            ->selectRaw('serie_id, MIN(titolo) as titolo, MIN(data_evento) as inizio, MAX(data_evento) as fine')
            ->groupBy('serie_id')
            ->orderByDesc('fine')
            ->limit(200)
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $serie): array => [
                (string) $serie->serie_id => $serie->titolo
                    .' (dal '.Carbon::parse($serie->inizio)->format('d/m/Y')
                    .' al '.Carbon::parse($serie->fine)->format('d/m/Y').')',
            ])
            ->all();
    }
}
