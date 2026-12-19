<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Settings\CarnetSettings;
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
     * Carnet in esaurimento secondo le soglie dell'associazione
     * (CarnetSettings, #115): non scaduti, con al massimo soglia_ingressi
     * ingressi rimasti (anche esauriti) oppure in scadenza entro
     * giorni_scadenza giorni con ingressi ancora da usare. Restano fuori i
     * soci che hanno già un altro carnet valido che non è a sua volta in
     * esaurimento: chi ha rinnovato sparisce dalla lista. Senza soglie
     * valgono i valori predefiniti.
     *
     * @param  Builder<Carnet>  $query
     * @return Builder<Carnet>
     */
    public function scopeInEsaurimento(Builder $query, ?CarnetSettings $soglie = null): Builder
    {
        $tabella = $query->getModel()->getTable();
        $sogliaIngressi = $soglie->soglia_ingressi ?? CarnetSettings::SOGLIA_INGRESSI_DEFAULT;
        $giorni = $soglie->giorni_scadenza ?? CarnetSettings::GIORNI_SCADENZA_DEFAULT;
        $oggi = now()->toDateString();
        $limite = now()->addDays($giorni)->toDateString();

        return $query
            ->where(fn (Builder $q) => $q->whereNull("{$tabella}.data_scadenza")
                ->orWhereDate("{$tabella}.data_scadenza", '>=', $oggi))
            ->where(function (Builder $q) use ($tabella, $sogliaIngressi, $giorni, $limite): void {
                $q->whereRaw("{$tabella}.ingressi_totali - {$tabella}.ingressi_usati <= ?", [$sogliaIngressi]);
                if ($giorni > 0) {
                    $q->orWhere(fn (Builder $s) => $s->whereDate("{$tabella}.data_scadenza", '<=', $limite)
                        ->whereColumn("{$tabella}.ingressi_usati", '<', "{$tabella}.ingressi_totali"));
                }
            })
            ->whereNotExists(function (QueryBuilder $altro) use ($tabella, $sogliaIngressi, $giorni, $oggi, $limite): void {
                $altro->selectRaw('1')
                    ->from($tabella.' as rinnovo')
                    ->whereColumn('rinnovo.socio_id', "{$tabella}.socio_id")
                    ->whereColumn('rinnovo.id', '!=', "{$tabella}.id")
                    ->whereRaw('rinnovo.ingressi_totali - rinnovo.ingressi_usati > ?', [$sogliaIngressi])
                    // Il rinnovo vale se non scade a sua volta entro la finestra
                    ->where(fn (QueryBuilder $q) => $q->whereNull('rinnovo.data_scadenza')
                        ->orWhereDate('rinnovo.data_scadenza', $giorni > 0 ? '>' : '>=', $giorni > 0 ? $limite : $oggi));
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
}
