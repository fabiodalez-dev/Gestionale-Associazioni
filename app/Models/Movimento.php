<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use App\Services\Economia\ChiusuraEsercizio;
use App\Services\Economia\IvaMovimento;
use App\Settings\AsdFiscoSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;

/**
 * Movimento di prima nota (f.13 del piano "Gestione 2"): entrata o uscita
 * con categoria, data e collegamento polimorfico opzionale all'origine
 * (Quota, Prenotazione o Donazione). L'unique su origine garantisce
 * l'idempotenza dei movimenti generati automaticamente post-pagamento.
 *
 * IVA (modalità ASD/SSD, issue #83): importo è sempre il lordo; aliquota o
 * codice di esenzione, imponibile, imposta e imposta detraibile sono
 * un'istantanea presa al salvataggio da IvaMovimento (eventi creating e saving), così
 * vale per ogni percorso di creazione. Vuoti per i movimenti istituzionali
 * e quando la modalità o l'IVA sono spente.
 *
 * @property string|null $sede_id
 */
class Movimento extends Model implements HasMedia
{
    use NelPerimetroSede;

    /** Sede vuota = di tutta l'associazione, visibile anche agli utenti limitati a una sede. */
    public const SEDE_FACOLTATIVA = true;

    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    public const TIPO_ENTRATA = 'entrata';

    public const TIPO_USCITA = 'uscita';

    public const TIPI = [
        self::TIPO_ENTRATA,
        self::TIPO_USCITA,
    ];

    /** Documenti da cui nasce il movimento e che hanno allegati propri. */
    public const ORIGINI_CON_ALLEGATI = [
        FatturaRicevuta::class,
        RimborsoSpese::class,
        InterventoAttrezzatura::class,
    ];

    protected $table = 'movimenti';

    protected $fillable = [
        'associazione_id',
        'sede_id',
        'tipo',
        'importo',
        'data',
        'categoria_id',
        // Natura fiscale (modalità ASD, fase 6); vuota = quella della categoria
        'natura',
        'progetto_id',
        'descrizione',
        'metodo',
        'origine_type',
        'origine_id',
        'registrato_da',
        'raccolta_id',
        'conto_id',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
            'aliquota_iva' => 'decimal:2',
            'imponibile' => 'decimal:2',
            'imposta' => 'decimal:2',
            'imposta_detraibile' => 'decimal:2',
            'data' => 'date',
        ];
    }

    /**
     * Prima dei trait: HaAllegati cancella i file su "deleting", quindi il
     * rifiuto di un'eliminazione deve arrivare prima.
     */
    protected static function booting(): void
    {
        // Esercizio chiuso: vale per ogni percorso che elimina dalla prima nota
        static::deleting(ChiusuraEsercizio::controlla(...));
        // Un'uscita già rendicontata non sparisce in silenzio dal rendiconto
        static::deleting(function (Movimento $movimento): void {
            if (SpesaCinquePerMille::allTenants()->where('movimento_id', $movimento->id)->exists()) {
                throw ValidationException::withMessages(['movimento' => 'Il movimento «'.$movimento->descrizione.'» è nel rendiconto del cinque per mille: toglilo prima da lì.']);
            }
            if (SpesaBando::allTenants()->where('movimento_id', $movimento->id)->exists()) {
                throw ValidationException::withMessages(['movimento' => 'Il movimento «'.$movimento->descrizione.'» è nel rendiconto di un bando: toglilo prima da lì.']);
            }
        });
    }

    protected static function booted(): void
    {
        // Campi IVA non assegnabili: li scrive solo IvaMovimento. creating e
        // non saving: alla creazione associazione_id arriva dal contesto
        // (BelongsToAssociazione, evento creating registrato prima di questo)
        $iva = fn (Movimento $movimento) => app(IvaMovimento::class)->applica($movimento);
        static::creating($iva);
        // Senza un conto scelto vale quello del metodo di pagamento
        static::creating(function (Movimento $movimento): void {
            $movimento->conto_id ??= Conto::perMetodo((string) $movimento->associazione_id, $movimento->metodo, $movimento->sede_id);
        });
        // saving e non updating: anche un salvataggio senza modifiche dà
        // l'IVA a un movimento commerciale registrato con l'IVA spenta
        static::saving(function (Movimento $movimento) use ($iva): void {
            if ($movimento->exists) {
                $iva($movimento);
            }
        });
        // Esercizio chiuso, dopo l'IVA: così conta anche ciò che l'IVA ha cambiato
        static::saving(ChiusuraEsercizio::controlla(...));
        // La riga della banca abbinata torna fra quelle da abbinare
        static::deleting(function (Movimento $movimento): void {
            RigaBanca::allTenants()->where('movimento_id', $movimento->id)->update(['stato' => RigaBanca::STATO_NUOVA, 'movimento_id' => null]);
            // E la data di un movimento ricorrente torna da registrare
            PropostaMovimento::allTenants()->where('movimento_id', $movimento->id)->update(['stato' => PropostaMovimento::DA_REGISTRARE, 'movimento_id' => null]);
        });
    }

    /**
     * In transazione, così il controllo sull'esercizio chiuso e la scrittura
     * stanno sotto lo stesso blocco (ChiusuraEsercizio::controlla).
     */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
    }

    /**
     * Ha l'istantanea IVA (movimento commerciale salvato con l'IVA attiva).
     */
    public function haIva(): bool
    {
        return $this->imponibile !== null;
    }

    /**
     * Etichetta del trattamento IVA condivisa da categorie e movimenti:
     * "IVA 22%" o il codice di esenzione (es. "N4").
     */
    public static function etichettaTrattamentoIva(float $aliquota, ?string $naturaIva): string
    {
        if ($naturaIva !== null && $naturaIva !== '') {
            return $naturaIva;
        }

        return 'IVA '.rtrim(rtrim(number_format($aliquota, 2, ',', ''), '0'), ',').'%';
    }

    public function etichettaIva(): string
    {
        return $this->haIva() ? self::etichettaTrattamentoIva((float) $this->aliquota_iva, $this->natura_iva) : '';
    }

    /**
     * Importo con segno: positivo per le entrate, negativo per le uscite
     * (saldo progressivo della prima nota).
     */
    public function importoConSegno(): float
    {
        $importo = (float) $this->importo;

        return $this->tipo === self::TIPO_USCITA ? -$importo : $importo;
    }

    /**
     * Natura fiscale (modalità ASD/SSD): quella del movimento, altrimenti
     * quella della categoria, altrimenti istituzionale.
     */
    public function naturaEffettiva(): string
    {
        return $this->natura ?? $this->categoria->natura ?? AsdFiscoSettings::NATURA_ISTITUZIONALE;
    }

    /**
     * @param  Builder<Movimento>  $query
     * @return Builder<Movimento>
     */
    public function scopeEntrate(Builder $query): Builder
    {
        return $query->where('tipo', self::TIPO_ENTRATA);
    }

    /**
     * @param  Builder<Movimento>  $query
     * @return Builder<Movimento>
     */
    public function scopeUscite(Builder $query): Builder
    {
        return $query->where('tipo', self::TIPO_USCITA);
    }

    /**
     * Uscite senza alcun file, né sul movimento né sul documento da cui nasce.
     *
     * @param  Builder<Movimento>  $query
     * @return Builder<Movimento>
     */
    public function scopeSenzaGiustificativo(Builder $query): Builder
    {
        $tipi = array_map(fn (string $classe) => (new $classe)->getMorphClass(), self::ORIGINI_CON_ALLEGATI);

        return $query->where('tipo', self::TIPO_USCITA)
            ->whereDoesntHave('media')
            ->where(fn (Builder $q) => $q
                ->whereNull('origine_type')
                ->orWhereNotIn('origine_type', $tipi)
                ->orWhereDoesntHaveMorph('origine', self::ORIGINI_CON_ALLEGATI, fn (Builder $origine) => $origine
                    // La nota spese la fa il gestionale: non prova la spesa
                    ->whereHas('media', fn (Builder $m) => $m->where('collection_name', '!=', RimborsoSpese::COLLEZIONE_DISTINTA))));
    }

    /** Fattura, rimborso o intervento da cui nasce il movimento, con i suoi allegati. */
    public function origineConAllegati(): FatturaRicevuta|RimborsoSpese|InterventoAttrezzatura|null
    {
        $origine = $this->origine;

        return $origine instanceof FatturaRicevuta || $origine instanceof RimborsoSpese || $origine instanceof InterventoAttrezzatura ? $origine : null;
    }

    /**
     * Movimenti del periodo [dal, al] (estremi inclusi).
     *
     * @param  Builder<Movimento>  $query
     * @return Builder<Movimento>
     */
    public function scopeDelPeriodo(Builder $query, \DateTimeInterface|string $dal, \DateTimeInterface|string $al): Builder
    {
        return $query->whereDate($query->qualifyColumn('data'), '>=', $dal)->whereDate($query->qualifyColumn('data'), '<=', $al);
    }

    /**
     * @return BelongsTo<CategoriaMovimento, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaMovimento::class, 'categoria_id');
    }

    /**
     * Progetto a cui il movimento è imputato (f.13 — piano "Organizzazione 3").
     *
     * @return BelongsTo<Progetto, $this>
     */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /**
     * Conto o cassa su cui sta il denaro.
     *
     * @return BelongsTo<Conto, $this>
     */
    public function conto(): BelongsTo
    {
        return $this->belongsTo(Conto::class, 'conto_id');
    }

    /**
     * Origine opzionale del movimento: Quota, Prenotazione o Donazione.
     *
     * @return MorphTo<Model, $this>
     */
    public function origine(): MorphTo
    {
        return $this->morphTo('origine');
    }

    /**
     * Admin che ha registrato il movimento manuale.
     *
     * @return BelongsTo<Utente, $this>
     */
    public function registratoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrato_da');
    }
}
