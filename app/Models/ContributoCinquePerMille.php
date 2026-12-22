<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Contributo del cinque per mille di un anno finanziario, con le spese di
 * prima nota che lo rendicontano. Regole: DPCM 23 luglio 2020 e linee guida
 * del Ministero del lavoro (D.D. 257 del 15 ottobre 2026).
 */
class ContributoCinquePerMille extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Macrovoci di spesa dei modelli A e B. */
    public const MACROVOCI = [
        '1' => 'Risorse umane',
        '2' => 'Spese di funzionamento',
        '3' => 'Spese per acquisto beni e servizi',
        '4.1' => 'Acquisto di beni o servizi strumentali oggetto di donazione',
        '4.2' => 'Erogazioni a proprie articolazioni territoriali e a soggetti collegati o affiliati',
        '4.3' => 'Erogazioni ad enti terzi',
        '4.4' => 'Erogazioni a persone fisiche',
        '4.5' => 'Altre spese per attività di interesse generale',
    ];

    /** Mai in contanti (linee guida, par. 9.1). */
    public const SOLO_TRACCIABILI = ['4.2', '4.3'];

    /** Da qui in su: trasmissione al Ministero e pubblicazione. */
    private const SOGLIA_TRASMISSIONE = 20000;

    protected $table = 'contributi_cinque_per_mille';

    protected $attributes = ['accantonamento' => 0];

    protected $fillable = [
        'associazione_id',
        'anno_finanziario',
        'importo',
        'data_percezione',
        'spese_dal',
        'accantonamento',
        'delibera',
        'finalita_accantonamento',
        'relazione',
        'redatto_il',
        'trasmesso_il',
        'pubblicato_il',
        'comunicato_il',
        'accantonamento_rendicontato_il',
    ];

    protected function casts(): array
    {
        return [
            'anno_finanziario' => 'integer',
            'importo' => 'decimal:2',
            'accantonamento' => 'decimal:2',
            'data_percezione' => 'immutable_date',
            'spese_dal' => 'immutable_date',
            'redatto_il' => 'immutable_date',
            'trasmesso_il' => 'immutable_date',
            'pubblicato_il' => 'immutable_date',
            'comunicato_il' => 'immutable_date',
            'accantonamento_rendicontato_il' => 'immutable_date',
        ];
    }

    /**
     * @return HasMany<SpesaCinquePerMille, $this>
     */
    public function spese(): HasMany
    {
        return $this->hasMany(SpesaCinquePerMille::class, 'contributo_id');
    }

    public function vaTrasmesso(): bool
    {
        return (float) $this->importo >= self::SOGLIA_TRASMISSIONE;
    }

    /**
     * Primo e ultimo giorno delle spese ammesse: 12 mesi dalla percezione,
     * 36 per quelle pagate con l'accantonamento.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function periodo(bool $daAccantonamento = false): array
    {
        $percezione = CarbonImmutable::parse($this->data_percezione);

        return [
            $this->spese_dal !== null ? CarbonImmutable::parse($this->spese_dal) : $percezione,
            $percezione->addMonthsNoOverflow($daAccantonamento ? 36 : 12),
        ];
    }

    /**
     * Adempimenti con la scadenza e la data in cui sono stati fatti.
     *
     * @return list<array{titolo: string, entro: CarbonImmutable, fatto: CarbonImmutable|null}>
     */
    public function adempimenti(): array
    {
        $redazione = $this->periodo()[1];
        $pubblicazione = $redazione->addDays(60);
        $data = fn (string $campo): ?CarbonImmutable => $this->getAttribute($campo);

        $righe = [['titolo' => 'Redigere rendiconto e relazione', 'entro' => $redazione, 'fatto' => $data('redatto_il')]];
        if ($this->vaTrasmesso()) {
            $righe[] = ['titolo' => 'Trasmettere al Ministero dalla piattaforma', 'entro' => $redazione->addDays(30), 'fatto' => $data('trasmesso_il')];
            $righe[] = ['titolo' => 'Pubblicare sul sito', 'entro' => $pubblicazione, 'fatto' => $data('pubblicato_il')];
            $righe[] = ['titolo' => 'Comunicare la pubblicazione', 'entro' => ($data('pubblicato_il') ?? $pubblicazione)->addDays(7), 'fatto' => $data('comunicato_il')];
        }
        if ((float) $this->accantonamento > 0) {
            $righe[] = ['titolo' => "Spendere e rendicontare l'accantonamento", 'entro' => $this->periodo(true)[1], 'fatto' => $data('accantonamento_rendicontato_il')];
        }

        return $righe;
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $voci = [];
        foreach (self::query()->get() as $contributo) {
            foreach ($contributo->adempimenti() as $adempimento) {
                if ($adempimento['fatto'] === null && $adempimento['entro']->betweenIncluded($dal, $al)) {
                    $voci[] = [
                        'titolo' => $adempimento['titolo'],
                        'dettaglio' => 'Cinque per mille '.$contributo->anno_finanziario,
                        'data' => $adempimento['entro'],
                        'url' => route('cinque-per-mille.show', $contributo),
                    ];
                }
            }
        }

        return $voci;
    }
}
