<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;

/**
 * Bando o contributo: scadenza della domanda, esito, periodo e voci di spesa
 * ammesse, rendiconto.
 */
class Bando extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const STATI = ['da_valutare' => 'Da valutare', 'presentato' => 'Presentato', 'vinto' => 'Finanziato', 'non_vinto' => 'Non finanziato'];

    protected $table = 'bandi';

    protected $attributes = [
        'stato' => 'da_valutare',
    ];

    protected $fillable = [
        'associazione_id',
        'titolo',
        'ente',
        'url',
        'stato',
        'scade_il',
        'importo_richiesto',
        'importo_assegnato',
        'spese_dal',
        'spese_al',
        'rendiconto_entro',
        'rendicontato_il',
        'progetto_id',
        'voci',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'scade_il' => 'date',
            'importo_richiesto' => 'decimal:2',
            'importo_assegnato' => 'decimal:2',
            'spese_dal' => 'date',
            'spese_al' => 'date',
            'rendiconto_entro' => 'date',
            'rendicontato_il' => 'date',
            'voci' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Progetto, $this>
     */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /**
     * @return HasMany<SpesaBando, $this>
     */
    public function spese(): HasMany
    {
        return $this->hasMany(SpesaBando::class, 'bando_id');
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $voci = [];
        foreach (self::query()->whereBetween('scade_il', [$dal, $al])->where('stato', 'da_valutare')->get() as $bando) {
            $voci[] = ['titolo' => 'Domanda per il bando '.$bando->titolo, 'dettaglio' => $bando->ente, 'data' => $bando->scade_il, 'url' => route('bandi.show', $bando)];
        }
        foreach (self::query()->whereBetween('rendiconto_entro', [$dal, $al])->where('stato', 'vinto')->whereNull('rendicontato_il')->get() as $bando) {
            $voci[] = ['titolo' => 'Rendiconto del bando '.$bando->titolo, 'dettaglio' => $bando->ente, 'data' => $bando->rendiconto_entro, 'url' => route('bandi.show', $bando)];
        }

        return $voci;
    }
}
