<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Firma tracciata sul modulo pubblico di iscrizione o pre-iscrizione
 * (modalità ASD/SSD, issue #83, fase 5). È una firma elettronica semplice:
 * l'immagine sta nel documento del socio collegato (disco privato), qui le
 * prove di contorno, cioè firmatario e veste (interessato o tutore), IP,
 * user agent, impronta SHA-256 del testo sottoscritto e ora della firma.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $socio_id
 * @property ?string $documento_socio_id
 * @property string $firmatario_nome
 * @property string $in_qualita_di
 * @property string $origine
 * @property ?string $ip
 * @property ?string $user_agent
 * @property string $testo_hash
 * @property Carbon $firmata_at
 */
class FirmaModulo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const IN_QUALITA_INTERESSATO = 'interessato';

    public const IN_QUALITA_TUTORE = 'tutore';

    /** @var array<string, string> */
    public const IN_QUALITA_DI = [
        self::IN_QUALITA_INTERESSATO => 'Interessato',
        self::IN_QUALITA_TUTORE => 'Genitore o tutore',
    ];

    /** Firma tracciata nel riquadro con il dito o il mouse. */
    public const MODALITA_DISEGNATA = 'disegnata';

    /** Nome scritto da tastiera e confermato, per chi non può disegnare (fase 8). */
    public const MODALITA_DIGITATA = 'digitata';

    protected $table = 'firme_modulo';

    /**
     * IP e user agent restano solo qui: il registro attività non li copia
     * (resterebbero anche dopo l'eliminazione del socio).
     *
     * @var list<string>
     */
    protected array $activityLogExcept = [
        'ip',
        'user_agent',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'modalita' => self::MODALITA_DISEGNATA,
    ];

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'documento_socio_id',
        'firmatario_nome',
        'in_qualita_di',
        'modalita',
        'origine',
        'ip',
        'user_agent',
        'testo_hash',
        'firmata_at',
    ];

    protected function casts(): array
    {
        return [
            'firmata_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<DocumentoSocio, $this>
     */
    public function documento(): BelongsTo
    {
        return $this->belongsTo(DocumentoSocio::class, 'documento_socio_id');
    }

    public function etichettaQualita(): string
    {
        return self::IN_QUALITA_DI[$this->in_qualita_di] ?? $this->in_qualita_di;
    }
}
