<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\PagatoConBonifico;
use App\Services\Economia\RimborsiSportivi;
use App\Settings\RimborsiSportiviSettings;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Richiesta di rimborso di un volontario (art. 17 D.Lgs. 117/2017): solo spese
 * sostenute davvero, con documento o, entro i limiti di legge, con
 * autocertificazione. A forfait solo per i volontari sportivi (art. 29 D.Lgs.
 * 36/2021), con regole proprie: vedi RimborsiSportivi.
 */
class RimborsoSpese extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati {
        registerMediaCollections as private registraAllegati;
    }
    use HasDefaultActivityLog;
    use HasUuids;
    use PagatoConBonifico;

    /** Autocertificazione: massimi per giorno e per mese (art. 17 comma 4). */
    public const LIMITE_GIORNO = 10;

    public const LIMITE_MESE = 150;

    public const TIPO_SPESE = 'spese';

    public const TIPO_FORFETTARIO = 'forfettario';

    /** Nota spese in PDF salvata al pagamento: non è un allegato caricato da qualcuno. */
    public const COLLEZIONE_DISTINTA = 'distinta';

    /** Proprietà dell'allegato con la firma del volontario, per le richieste su carta. */
    public const MODULO_FIRMATO = 'modulo_firmato';

    public const STATO_RICHIESTO = 'richiesto';

    public const STATO_APPROVATO = 'approvato';

    public const STATO_RIFIUTATO = 'rifiutato';

    public const STATO_PAGATO = 'pagato';

    public const STATI = [
        self::STATO_RICHIESTO => 'Da approvare',
        self::STATO_APPROVATO => 'Da pagare',
        self::STATO_PAGATO => 'Pagati',
        self::STATO_RIFIUTATO => 'Rifiutati',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['iban', 'intestatario_conto'];

    protected $table = 'rimborsi_spese';

    protected $attributes = [
        'stato' => 'richiesto',
        'tipo' => self::TIPO_SPESE,
        'su_carta' => false,
    ];

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'descrizione',
        'voci',
        'totale',
        'stato',
        'motivazione',
        'deciso_da',
        'deciso_il',
        'pagato_il',
        'tipo',
        'manifestazione',
        'data_manifestazione',
        'su_carta',
        'iban',
        'intestatario_conto',
    ];

    protected function casts(): array
    {
        return [
            'voci' => 'array',
            'totale' => 'decimal:2',
            'deciso_il' => 'datetime',
            'pagato_il' => 'date',
            'data_manifestazione' => 'date',
            // La dichiarazione è sul modulo firmato, registrato dalla segreteria
            'su_carta' => 'boolean',
            'iban' => 'encrypted',
        ];
    }

    /** Finché il bonifico non è partito l'IBAN si può scrivere o correggere. */
    public function daPagare(): bool
    {
        return in_array($this->stato, [self::STATO_RICHIESTO, self::STATO_APPROVATO], true);
    }

    /** Chi ha chiesto il rimborso non cambia il conto già visto da chi ha approvato: può solo aggiungerlo se manca. */
    public function ibanDalVolontario(): bool
    {
        return $this->stato === self::STATO_RICHIESTO || ($this->stato === self::STATO_APPROVATO && $this->iban === null);
    }

    /** Toglie il conto, anche dalle copie nelle distinte dei bonifici. */
    public function togliConto(): void
    {
        $this->update(['iban' => null, 'intestatario_conto' => null]);
        $this->bonifici()->get()->each->update(['iban' => null, 'beneficiario' => null]);
    }

    public function registerMediaCollections(): void
    {
        $this->registraAllegati();
        $this->addMediaCollection(self::COLLEZIONE_DISTINTA)->useDisk('media_private')->singleFile();
    }

    /**
     * Come si arriva all'importo di una riga a chilometri; null per le altre.
     *
     * @param  array<string, mixed>  $voce
     *
     * @api usato dalle viste: dettaglio e nota spese
     */
    public static function conto(array $voce): ?string
    {
        if (! isset($voce['km'], $voce['tariffa_km'])) {
            return null;
        }
        $numero = fn (mixed $n, int $decimali): string => rtrim(rtrim(number_format((float) $n, $decimali, ',', ''), '0'), ',');

        return $numero($voce['km'], 1).' km × '.$numero($voce['tariffa_km'], 4).' €/km'.(filled($voce['veicolo'] ?? null) ? ', '.$voce['veicolo'] : '');
    }

    /** Comunicazione trimestrale dei forfettari al Registro delle attività sportive. */
    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $associazione = Associazione::query()->find((string) self::currentAssociazioneId());
        if ($associazione === null || ! $associazione->asd()->attiva) {
            return [];
        }
        $comunicati = $associazione->impostazioni(RimborsiSportiviSettings::class)->comunicati;

        // Una scadenza cade entro quattro mesi dal primo giorno del suo trimestre
        return array_values(self::query()->where('tipo', self::TIPO_FORFETTARIO)->whereIn('stato', [self::STATO_APPROVATO, self::STATO_PAGATO])
            ->whereDate('data_manifestazione', '>=', Carbon::instance($dal)->subMonths(5))->whereDate('data_manifestazione', '<=', $al)
            ->get(['id', 'data_manifestazione', 'totale'])
            ->groupBy(fn (self $r) => $r->data_manifestazione?->year.'-'.$r->data_manifestazione?->quarter)
            ->reject(fn ($righe, string $trimestre) => ($comunicati[$trimestre] ?? null) === RimborsiSportivi::impronta($righe))
            ->map(function ($righe, string $trimestre): array {
                [$anno, $numero] = array_map('intval', explode('-', $trimestre));

                return [
                    'titolo' => 'Comunicare al Registro i rimborsi ai volontari sportivi',
                    'dettaglio' => number_format((float) $righe->sum('totale'), 2, ',', '.')." €, trimestre {$numero} del {$anno}",
                    'data' => RimborsiSportivi::entro($anno, $numero),
                    'url' => route('rimborsi-sportivi.index', ['anno' => $anno, 'trimestre' => $numero]),
                ];
            })
            ->filter(fn (array $s) => $s['data']->betweenIncluded($dal, $al))->all());
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function deciso(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'deciso_da');
    }
}
