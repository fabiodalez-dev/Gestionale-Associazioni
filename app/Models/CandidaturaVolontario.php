<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chi si è proposto dal sito per una posizione da volontario. Sono recapiti:
 * quelle di tutta l'associazione le vede solo chi vede tutte le sedi.
 */
class CandidaturaVolontario extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSede;

    public const NUOVA = 'nuova';

    public const COLLOQUIO = 'colloquio';

    public const ACCOLTA = 'accolta';

    public const RIFIUTATA = 'rifiutata';

    /** @var array<string, string> */
    public const STATI = [self::NUOVA => 'Nuova', self::COLLOQUIO => 'Colloquio', self::ACCOLTA => 'Accolta', self::RIFIUTATA => 'Rifiutata'];

    /** Ancora da decidere. */
    public const APERTE = [self::NUOVA, self::COLLOQUIO];

    protected $table = 'candidature_volontari';

    protected $attributes = ['stato' => self::NUOVA];

    protected $fillable = [
        'associazione_id', 'mansione_id', 'posizione', 'sede_id', 'nome', 'cognome', 'email', 'telefono', 'data_nascita',
        'tutore_nome', 'tutore_telefono', 'tutore_email', 'messaggio', 'stato', 'note', 'socio_id', 'decisa_il',
    ];

    /** @var list<string> il registro delle modifiche resta dopo la cancellazione: niente dati della persona */
    protected array $activityLogExcept = [
        'nome', 'cognome', 'email', 'telefono', 'data_nascita', 'tutore_nome', 'tutore_telefono', 'tutore_email', 'messaggio', 'note',
    ];

    protected function casts(): array
    {
        return ['data_nascita' => 'date', 'decisa_il' => 'datetime'];
    }

    /**
     * @return BelongsTo<Mansione, $this>
     */
    public function mansione(): BelongsTo
    {
        return $this->belongsTo(Mansione::class, 'mansione_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    public function getNomeCompletoAttribute(): string
    {
        return $this->nome.' '.$this->cognome;
    }

    public function aperta(): bool
    {
        return in_array($this->stato, self::APERTE, true);
    }

    public function minorenne(): bool
    {
        return $this->data_nascita->diffInYears(OraItaliana::oggi()) < 18;
    }

    /** La stessa persona, senza guardare maiuscole e spazi. */
    public function stessoNome(string $nome, string $cognome): bool
    {
        $pulisci = fn (string $n, string $c): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($n).' '.trim($c)));

        return $pulisci($this->nome, $this->cognome) === $pulisci($nome, $cognome);
    }
}
