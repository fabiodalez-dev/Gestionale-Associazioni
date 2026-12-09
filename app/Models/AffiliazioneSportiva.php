<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Affiliazione dell'associazione a una federazione sportiva nazionale,
 * disciplina associata o ente di promozione sportiva (modalità ASD/SSD,
 * issue #83). Si gestisce dalla configurazione "Modalità ASD/SSD".
 */
class AffiliazioneSportiva extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPI = [
        'fsn' => 'FSN - Federazione sportiva nazionale',
        'dsa' => 'DSA - Disciplina sportiva associata',
        'eps' => 'EPS - Ente di promozione sportiva',
        'altro' => 'Altro',
    ];

    protected $table = 'affiliazioni_sportive';

    protected $fillable = [
        'associazione_id',
        'tipo',
        'nome',
        'sigla',
        'codice_affiliazione',
        'attiva',
    ];

    protected function casts(): array
    {
        return [
            'attiva' => 'boolean',
        ];
    }

    /** Nome breve per elenchi e select: la sigla se c'è, altrimenti il nome. */
    public function etichetta(): string
    {
        return filled($this->sigla) ? $this->sigla.' - '.$this->nome : (string) $this->nome;
    }

    /**
     * @return HasMany<TesseramentoSportivo, $this>
     */
    public function tesseramenti(): HasMany
    {
        return $this->hasMany(TesseramentoSportivo::class, 'affiliazione_id');
    }
}
