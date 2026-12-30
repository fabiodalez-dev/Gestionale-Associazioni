<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Rules\Iban;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;

/**
 * Fattura di un fornitore, inserita a mano o letta dal file XML. Il pagamento
 * crea l'uscita in prima nota.
 */
class FatturaRicevuta extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPO_NOTA_CREDITO = 'TD04';

    /** Come si paga (codici della fattura elettronica); solo MP05 è un bonifico. */
    public const BONIFICO = 'MP05';

    public const MODALITA = [
        'MP01' => 'Contanti', 'MP02' => 'Assegno', 'MP03' => 'Assegno circolare', 'MP04' => 'Contanti presso tesoreria', 'MP05' => 'Bonifico',
        'MP06' => 'Vaglia cambiario', 'MP07' => 'Bollettino bancario', 'MP08' => 'Carta', 'MP09' => 'RID', 'MP10' => 'RID utenze', 'MP11' => 'RID veloce',
        'MP12' => 'Ricevuta bancaria (RiBa)', 'MP13' => 'MAV', 'MP14' => 'Quietanza erario', 'MP15' => 'Giroconto', 'MP16' => 'Domiciliazione bancaria',
        'MP17' => 'Domiciliazione postale', 'MP18' => 'Bollettino postale', 'MP19' => 'Addebito diretto SEPA', 'MP20' => 'Addebito diretto SEPA CORE',
        'MP21' => 'Addebito diretto SEPA B2B', 'MP22' => 'Trattenuta su somme già riscosse', 'MP23' => 'PagoPA',
    ];

    protected $table = 'fatture_ricevute';

    protected $attributes = [
        'tipo' => 'TD01',
        'imposta' => 0,
        'ritenuta' => 0,
        'pagamento_diverso' => false,
    ];

    protected $fillable = [
        'associazione_id',
        'contatto_esterno_id',
        'categoria_id',
        'tipo',
        'fornitore',
        'numero',
        'data',
        'scadenza',
        'descrizione',
        'aliquota_iva',
        'imposta',
        'totale',
        'ritenuta',
        'pagata_il',
        'iban',
        'modalita_pagamento',
        'pagamento_diverso',
        'iban_confermato',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'scadenza' => 'date',
            'aliquota_iva' => 'decimal:2',
            'imposta' => 'decimal:2',
            'totale' => 'decimal:2',
            'ritenuta' => 'decimal:2',
            'pagata_il' => 'date',
            'pagamento_diverso' => 'boolean',
            'iban_confermato' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ContattoEsterno, $this>
     */
    public function contattoEsterno(): BelongsTo
    {
        return $this->belongsTo(ContattoEsterno::class, 'contatto_esterno_id');
    }

    /**
     * @return BelongsTo<CategoriaMovimento, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaMovimento::class, 'categoria_id');
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereNull('pagata_il')
            ->whereDate('scadenza', '>=', $dal)->whereDate('scadenza', '<=', $al)->get()
            ->map(fn (FatturaRicevuta $f) => [
                'titolo' => ($f->isNotaCredito() ? 'Nota di credito ' : 'Pagare fattura ').$f->numero.' di '.$f->fornitore,
                'dettaglio' => '€ '.number_format($f->daPagare(), 2, ',', '.'),
                'data' => $f->scadenza,
                'url' => route('fatture-ricevute.index', ['anno' => $f->data->year]),
            ])->values()->all();
    }

    /** Importo del bonifico: la ritenuta d'acconto si versa a parte con l'F24. */
    public function daPagare(): float
    {
        return (ScorporoIva::inCentesimi($this->totale) - ScorporoIva::inCentesimi($this->ritenuta)) / 100;
    }

    /**
     * Primo pagamento su un conto che non si può confrontare con niente.
     *
     * @param  array<string, non-empty-list<string>>|null  $noti  di ibanNoti(), se già letti
     */
    public function ibanMaiUsato(?array $noti = null): bool
    {
        return $this->iban !== null && $this->pagata_il === null && ! $this->isNotaCredito() && array_diff_key($noti ?? $this->ibanNoti(), ['da_confermare' => 1]) === [];
    }

    /**
     * Conto della scheda collegata, e conti già usati per chi ha questo nome:
     * una fattura falsa può avere il nome giusto e la partita IVA di un altro.
     * Di una fattura pagata vale solo il conto confermato: può essere stata
     * pagata in contanti, o su un altro conto proprio perché questo era sospetto.
     * Gli altri stanno in `da_confermare`: bastano per dire che il conto è
     * cambiato, non per considerarlo conosciuto.
     *
     * @return array<string, non-empty-list<string>>
     */
    public function ibanNoti(): array
    {
        if ($this->iban === null || $this->pagata_il !== null || $this->isNotaCredito()) {
            return [];
        }
        $scheda = Iban::pulito($this->contattoEsterno?->iban);
        $pagate = self::query()->whereNotNull('pagata_il')->whereNotNull('iban')
            ->where(fn (Builder $q) => $q->where('fornitore', $this->fornitore)
                ->when($this->contatto_esterno_id, fn (Builder $q, string $id) => $q->orWhere('contatto_esterno_id', $id)))
            ->get(['iban', 'iban_confermato']);
        $omonimi = ContattoEsterno::query()->where('nome', $this->fornitore)->whereNotNull('iban')->pluck('iban');
        $gruppi = ['scheda' => collect([$scheda]), 'usati' => $pagate->where('iban_confermato', true)->pluck('iban')->concat($omonimi), 'da_confermare' => $pagate->where('iban_confermato', false)->pluck('iban')];

        return array_filter(array_map(fn (Collection $conti): array => $conti->map(fn (mixed $i): ?string => Iban::pulito((string) $i))->filter()->unique()->values()->all(), $gruppi));
    }

    /**
     * Cosa controllare prima di pagare. Un IBAN diverso da quello del
     * fornitore è il segno tipico di una fattura contraffatta.
     *
     * @param  array<string, non-empty-list<string>>|null  $noti  di ibanNoti(), se già letti
     * @return list<string>
     */
    public function avvisiPagamento(?array $noti = null): array
    {
        if ($this->isNotaCredito() || $this->pagata_il !== null) {
            return [];
        }
        $avvisi = [];
        $noti ??= $this->ibanNoti();
        // Uno solo dei confronti che non torna basta
        $incerti = $noti['da_confermare'] ?? [];
        unset($noti['da_confermare']);
        $diversi = array_filter($noti, fn (array $conti): bool => ! in_array($this->iban, $conti, true));
        if ($diversi !== []) {
            $avvisi[] = 'L\'IBAN della fattura ('.$this->iban.') è diverso da quello conosciuto del fornitore ('.implode(', ', array_unique(array_merge(...array_values($diversi)))).'): prima di pagare chiedi conferma a un recapito che conosci già, non a quello scritto nella fattura.';
        } elseif ($noti === [] && $incerti !== [] && ! in_array($this->iban, $incerti, true)) {
            $avvisi[] = 'L\'IBAN della fattura ('.$this->iban.') è diverso da quello delle fatture già pagate a questo fornitore ('.implode(', ', $incerti).'), che nessuno ha confermato: chiedi quale dei due è giusto a un recapito che conosci già.';
        }
        if ($this->modalita_pagamento !== null && $this->modalita_pagamento !== self::BONIFICO) {
            $avvisi[] = 'La fattura prevede '.lcfirst(self::MODALITA[$this->modalita_pagamento] ?? $this->modalita_pagamento).': controlla che non sia già pagata o addebitata.';
        }
        if ($this->pagamento_diverso) {
            $avvisi[] = 'La fattura indica più pagamenti o un importo diverso dal totale: controlla quanto pagare.';
        }

        return $avvisi;
    }

    public function isNotaCredito(): bool
    {
        return $this->tipo === self::TIPO_NOTA_CREDITO;
    }
}
