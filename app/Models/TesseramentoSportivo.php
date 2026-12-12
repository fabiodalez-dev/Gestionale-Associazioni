<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tesseramento sportivo di un socio presso una federazione o un ente di
 * promozione (modalità ASD/SSD, issue #83), per stagione: `stagione` è
 * l'anno in cui comincia, come anno_validita delle tessere (vedi
 * AnnoSociale). `ente_nome` copia il nome dell'affiliazione e resta se
 * l'affiliazione viene eliminata.
 */
class TesseramentoSportivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const QUALIFICHE = [
        'atleta' => 'Atleta',
        'tecnico' => 'Tecnico / istruttore',
        'dirigente' => 'Dirigente',
        'giudice' => 'Giudice / arbitro',
        'altro' => 'Altro',
    ];

    protected $table = 'tesseramenti_sportivi';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'affiliazione_id',
        'ente_nome',
        'numero_tessera',
        'disciplina',
        'qualifica_sportiva',
        'agonista',
        'stagione',
        'data_inizio',
        'data_scadenza',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'agonista' => 'boolean',
            'stagione' => 'integer',
            'data_inizio' => 'date',
            'data_scadenza' => 'date',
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
     * @return BelongsTo<AffiliazioneSportiva, $this>
     */
    public function affiliazione(): BelongsTo
    {
        return $this->belongsTo(AffiliazioneSportiva::class, 'affiliazione_id');
    }

    public function etichettaQualifica(): string
    {
        return self::QUALIFICHE[$this->qualifica_sportiva] ?? (string) $this->qualifica_sportiva;
    }
}
