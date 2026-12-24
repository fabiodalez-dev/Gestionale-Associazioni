<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\HasMedia;

/**
 * Abilitazione di un socio, o di un istruttore che non è socio. Un rinnovo è
 * una riga nuova. Chi è limitato a una sede vede solo quelle dei suoi soci.
 */
class Abilitazione extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    protected $table = 'abilitazioni';

    protected $fillable = [
        'associazione_id', 'tipo_id', 'socio_id', 'istruttore_id', 'conseguita_il', 'scade_il', 'ente', 'registrata_da', 'promemoria',
    ];

    protected function casts(): array
    {
        return ['conseguita_il' => 'date', 'scade_il' => 'date', 'promemoria' => 'integer'];
    }

    /**
     * @return BelongsTo<TipoAbilitazione, $this>
     */
    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoAbilitazione::class, 'tipo_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Istruttore, $this>
     */
    public function istruttore(): BelongsTo
    {
        return $this->belongsTo(Istruttore::class, 'istruttore_id');
    }

    /**
     * Anche quella di un istruttore esterno o di un'altra sede, per chi può
     * aprire la scheda dell'istruttore: lì l'ha vista e registrata.
     */
    public static function trova(string $id): self
    {
        $abilitazione = self::query()->withoutGlobalScope('sede')->findOrFail($id);
        if (! self::query()->whereKey($id)->exists()) {
            $istruttori = Istruttore::query()
                ->where($abilitazione->socio_id !== null ? 'socio_id' : 'id', $abilitazione->socio_id ?? $abilitazione->istruttore_id)->get();
            abort_unless($istruttori->contains(fn (Istruttore $i): bool => Gate::allows('view', $i)), 404);
            $abilitazione->setRelation('socio', $abilitazione->socio()->withoutGlobalScope('sede')->withTrashed()->first());
        }

        return $abilitazione;
    }

    public function resolveRouteBinding($value, $field = null): self
    {
        return self::trova((string) $value);
    }

    public function persona(): Socio|Istruttore|null
    {
        return $this->socio ?? $this->istruttore;
    }

    /** Titolo nella pagina degli allegati. */
    public function getTitoloAttribute(): string
    {
        return $this->tipo?->nome.' di '.$this->persona()?->nome_completo;
    }

    public function scaduta(): bool
    {
        return $this->scade_il !== null && $this->scade_il->toDateString() < now('Europe/Rome')->toDateString();
    }

    /**
     * Senza un rinnovo dello stesso tipo, di persone ancora attive.
     *
     * @param  Builder<Abilitazione>  $query
     * @return Builder<Abilitazione>
     */
    public function scopeDaRinnovare(Builder $query): Builder
    {
        return $query
            ->whereNotNull('abilitazioni.scade_il')
            ->where(fn (Builder $q) => $q
                ->whereHas('socio', fn (Builder $s) => $s->where(fn (Builder $x) => $x->where('stato', Socio::STATO_ATTIVO)
                    ->orWhereIn('id', Istruttore::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('attivo', true)->whereNotNull('socio_id')->select('socio_id'))))
                ->orWhereHas('istruttore', fn (Builder $i) => $i->where('attivo', true)))
            ->whereNotExists(fn ($dopo) => $dopo->from('abilitazioni as dopo')
                ->whereColumn('dopo.tipo_id', 'abilitazioni.tipo_id')
                ->where(fn ($q) => $q->whereColumn('dopo.socio_id', 'abilitazioni.socio_id')->orWhereColumn('dopo.istruttore_id', 'abilitazioni.istruttore_id'))
                ->where(fn ($q) => $q->whereNull('dopo.scade_il')->orWhereColumn('dopo.scade_il', '>', 'abilitazioni.scade_il')));
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->daRinnovare()->whereBetween('scade_il', [$dal, $al])
            ->when(! Gate::allows('riservate', self::class), fn (Builder $q) => $q->whereHas('tipo', fn (Builder $t) => $t->where('riservata', false)))
            // Come nella tabella: gli istruttori che non sono soci solo per chi può vederli
            ->when(! Gate::allows('viewAny', Istruttore::class), fn (Builder $q) => $q->whereNotNull('abilitazioni.socio_id'))
            ->with(['tipo', 'socio', 'istruttore'])->get()
            ->map(fn (self $a) => [
                'titolo' => 'Scade: '.$a->tipo?->nome,
                'dettaglio' => (string) $a->persona()?->nome_completo,
                'data' => $a->scade_il,
                'url' => $a->socio_id !== null ? route('abilitazioni.socio', $a->socio_id) : route('abilitazioni.istruttore', $a->istruttore_id),
            ])->values()->all();
    }
}
