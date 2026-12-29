<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Email\DestinatariIscritti;
use App\Services\EventiVita\SociLontani;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Comunicazione o newsletter che parte da una data scelta. Testo e destinatari
 * restano come li ha scritti l'autore: si risolvono solo quando si accoda.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $tipo
 * @property string $oggetto
 * @property string|null $corpo_html
 * @property list<string>|null $annunci_ids
 * @property string $recipient_type
 * @property string|null $recipient_filter_id
 * @property list<string>|null $sedi_ids
 * @property Carbon $invia_dal
 * @property string $stato
 * @property string|null $motivo
 * @property int|null $destinatari
 * @property Carbon|null $accodata_il
 * @property string|null $creata_da
 * @property Carbon|null $created_at
 * @property-read Utente|null $autore
 */
class ComunicazioneProgrammata extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** L'app lavora in UTC; chi programma legge e scrive l'ora italiana. */
    public const FUSO = 'Europe/Rome';

    public const TIPO_COMUNICAZIONE = 'comunicazione';

    public const TIPO_NEWSLETTER = 'newsletter';

    public const STATO_PROGRAMMATA = 'programmata';

    public const STATO_ACCODATA = 'accodata';

    public const STATO_NON_INVIATA = 'non_inviata';

    public const STATO_ANNULLATA = 'annullata';

    /** Stati da cui si può ancora modificare, annullare o inviare subito. */
    public const APERTI = [self::STATO_PROGRAMMATA, self::STATO_NON_INVIATA];

    /** @var array<string, array{0: class-string<Model>, 1: string, 2: string}> modello, colonna del nome, etichetta */
    private const FILTRI = [
        'category' => [CategoriaSocio::class, 'nome', 'Categoria'],
        'section' => [Sede::class, 'nome', 'Sede'],
        'tag' => [Tag::class, 'nome_tag', 'Tag'],
        'gruppo' => [GruppoDinamico::class, 'nome_gruppo', 'Gruppo'],
    ];

    protected $table = 'comunicazioni_programmate';

    protected $fillable = [
        'associazione_id', 'tipo', 'oggetto', 'corpo_html', 'annunci_ids', 'recipient_type', 'recipient_filter_id',
        'sedi_ids', 'invia_dal', 'stato', 'motivo', 'batch_id', 'destinatari', 'accodata_il', 'creata_da',
    ];

    protected function casts(): array
    {
        return [
            'annunci_ids' => 'array',
            'sedi_ids' => 'array',
            'invia_dal' => 'datetime',
            'accodata_il' => 'datetime',
            'destinatari' => 'integer',
        ];
    }

    /** @return BelongsTo<Utente, $this> */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'creata_da');
    }

    public function isAperta(): bool
    {
        return in_array($this->stato, self::APERTI, true);
    }

    public function isNewsletter(): bool
    {
        return $this->tipo === self::TIPO_NEWSLETTER;
    }

    /** A chi è destinata, in chiaro; null se ciò che si era scelto non esiste più. */
    public function destinazione(): ?string
    {
        if ($this->recipient_type === SociLontani::DESTINATARI) {
            $associazione = Associazione::query()->find($this->associazione_id);

            return SociLontani::attivo($associazione) && SociLontani::mesi($this->recipient_filter_id) !== null ? "Soci che non si vedono da {$this->recipient_filter_id} mesi" : null;
        }
        $filtri = self::FILTRI + DestinatariIscritti::TIPI;
        if (! isset($filtri[$this->recipient_type])) {
            return 'Tutti i soci attivi';
        }
        [$modello, $colonna, $etichetta] = $filtri[$this->recipient_type];
        $nome = $modello::query()->withoutGlobalScopes()->where('associazione_id', $this->associazione_id)->whereKey($this->recipient_filter_id)
            ->when(in_array(SoftDeletes::class, class_uses_recursive($modello), true), fn ($q) => $q->whereNull('deleted_at'))->value($colonna);

        return $nome === null ? null : "{$etichetta}: {$nome}";
    }

    public static function daOraItaliana(string $orario): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $orario, self::FUSO)->utc();
    }

    /** @return list<string|Closure> */
    public static function regoleOrario(): array
    {
        return ['bail', 'nullable', 'string', 'date_format:Y-m-d\TH:i', function (string $campo, string $valore, Closure $rifiuta): void {
            $quando = self::daOraItaliana($valore);
            if ($quando->isPast() || $quando->gt(now()->addYear())) {
                $rifiuta('Scegli una data futura, entro un anno.');
            }
        }];
    }
}
