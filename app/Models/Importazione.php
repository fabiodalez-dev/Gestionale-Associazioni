<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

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
 * @property string $stato
 * @property string|null $percorso_file
 * @property string|null $formato_file
 * @property array<int, string|null>|null $mappatura
 * @property int $riga_successiva
 * @property int|null $righe_totali
 * @property array{soci?: array<string, int>, numeri?: array<string, true>, avvisi?: list<array{riga: int, avvisi: list<string>}>}|null $stato_blocchi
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

    /** Import a blocchi (#57) non ancora finito: si riprende dalla riga_successiva. */
    public const STATO_IN_CORSO = 'in_corso';

    public const STATO_COMPLETATA = 'completata';

    /** Import a blocchi fermato (dall'utente o perché abbandonato): i blocchi già fatti restano. */
    public const STATO_INTERROTTA = 'interrotta';

    public const STATI = [
        self::STATO_IN_CORSO => 'In corso',
        self::STATO_COMPLETATA => 'Completata',
        self::STATO_INTERROTTA => 'Interrotta',
    ];

    protected $table = 'importazioni';

    protected $fillable = [
        'associazione_id',
        'utente_id',
        'tipo',
        'stato',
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
            'mappatura' => 'array',
            'riga_successiva' => 'integer',
            'righe_totali' => 'integer',
            'stato_blocchi' => 'array',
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
     * Il file parcheggiato di un import a blocchi non sopravvive al record.
     */
    protected function pruning(): void
    {
        $this->eliminaFile();
    }

    public function inCorso(): bool
    {
        return $this->stato === self::STATO_IN_CORSO;
    }

    public function etichettaStato(): string
    {
        return self::STATI[$this->stato] ?? $this->stato;
    }

    /**
     * Avanzamento in percentuale (0-100) sul totale stimato delle righe.
     */
    public function percentuale(): int
    {
        if (! $this->inCorso()) {
            return 100;
        }

        $totale = (int) $this->righe_totali;

        if ($totale <= 1) {
            return 0;
        }

        // riga_successiva è una riga del file (la 1 è l'intestazione)
        $fatte = max(0, $this->riga_successiva - 2);

        return (int) min(99, floor($fatte * 100 / ($totale - 1)));
    }

    /**
     * Avvisi non bloccanti sul codice fiscale (#59) delle righe importate,
     * accumulati blocco per blocco (#57) in stato_blocchi: restano anche a
     * import concluso o interrotto, per il resoconto nel dettaglio.
     *
     * @return list<array{riga: int, avvisi: list<string>}>
     */
    public function avvisi(): array
    {
        return $this->stato_blocchi['avvisi'] ?? [];
    }

    /**
     * Cancella il file parcheggiato (dati personali) e azzera il riferimento.
     */
    public function eliminaFile(): void
    {
        if (filled($this->percorso_file)) {
            Storage::disk('local')->delete($this->percorso_file);
        }

        $this->percorso_file = null;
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
