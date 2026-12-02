<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un import da file eseguito (#55): conteggi, durata ed errori per riga.
 * Contiene le righe grezze scartate (dati personali): model:prune lo
 * cancella dopo MESI_CONSERVAZIONE mesi, errori compresi (cascade).
 *
 * @property string $id
 * @property string $associazione_id
 * @property string|null $utente_id
 * @property string $tipo
 * @property string $nome_file
 * @property list<string>|null $intestazioni
 * @property int $righe_lette
 * @property int $create
 * @property int $aggiornate
 * @property int $scartate
 * @property int $invariate
 * @property int $non_trovate
 * @property int $durata_ms
 */
class Importazione extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use Prunable;

    public const TIPO_SOCI = 'soci';

    public const TIPO_AGGIORNAMENTO_SOCI = 'aggiornamento_soci';

    public const TIPI = [
        self::TIPO_SOCI => 'Import soci',
        self::TIPO_AGGIORNAMENTO_SOCI => 'Aggiornamento soci',
    ];

    public const MESI_CONSERVAZIONE = 12;

    protected $table = 'importazioni';

    protected $fillable = [
        'associazione_id',
        'utente_id',
        'tipo',
        'nome_file',
        'intestazioni',
        'righe_lette',
        'create',
        'aggiornate',
        'scartate',
        'invariate',
        'non_trovate',
        'durata_ms',
    ];

    protected function casts(): array
    {
        return [
            'intestazioni' => 'array',
            'righe_lette' => 'integer',
            'create' => 'integer',
            'aggiornate' => 'integer',
            'scartate' => 'integer',
            'invariate' => 'integer',
            'non_trovate' => 'integer',
            'durata_ms' => 'integer',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('created_at', '<', now()->subMonths(self::MESI_CONSERVAZIONE));
    }

    /**
     * @return HasMany<ImportazioneErrore, $this>
     */
    public function errori(): HasMany
    {
        return $this->hasMany(ImportazioneErrore::class)->orderBy('riga')->orderBy('id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class);
    }

    public function etichettaTipo(): string
    {
        return self::TIPI[$this->tipo] ?? $this->tipo;
    }
}
