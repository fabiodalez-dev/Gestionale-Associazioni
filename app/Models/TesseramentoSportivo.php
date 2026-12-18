<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tesseramento sportivo del socio (#100, parte della #83): la tessera di un
 * ente sportivo (CONI, Federazione Sportiva Nazionale, Disciplina Sportiva
 * Associata o Ente di Promozione Sportiva) per una disciplina e una
 * stagione. È distinto dalla tessera associativa (Tessera): il numero qui è
 * quello rilasciato dall'ente. Un socio può averne più di uno per stagione.
 */
class TesseramentoSportivo extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const TIPI_ENTE = [
        'FSN' => 'Federazione Sportiva Nazionale (FSN)',
        'DSA' => 'Disciplina Sportiva Associata (DSA)',
        'EPS' => 'Ente di Promozione Sportiva (EPS)',
        'CONI' => 'CONI',
    ];

    protected $table = 'tesseramenti_sportivi';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'ente_tipo',
        'ente_nome',
        'numero_tessera',
        'disciplina',
        'stagione',
    ];

    /**
     * Ente con il tipo tra parentesi, per elenchi ed export: "FIGC (FSN)".
     * Per il CONI il tipo coincide con il nome e non si ripete.
     */
    public function enteCompleto(): string
    {
        if (mb_strtoupper($this->ente_nome) === $this->ente_tipo) {
            return $this->ente_nome;
        }

        return "{$this->ente_nome} ({$this->ente_tipo})";
    }

    /**
     * Stagione sportiva proposta per un nuovo tesseramento: da settembre
     * quella che comincia nell'anno, prima quella iniziata l'anno precedente
     * (es. 2026/2027). Quando l'anno sportivo sarà configurabile (#99) il
     * mese di inizio verrà da lì.
     */
    public static function stagioneCorrente(?\DateTimeInterface $data = null): string
    {
        $data ??= now();
        $anno = (int) $data->format('Y');
        $inizio = (int) $data->format('n') >= 9 ? $anno : $anno - 1;

        return $inizio.'/'.($inizio + 1);
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }
}
