<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Lotteria, tombola o pesca di beneficenza. Limiti, comunicazione e documenti
 * sono quelli degli artt. 13 e 14 del DPR 430/2001.
 */
class ManifestazioneSorte extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const LOTTERIA = 'lotteria';

    public const TOMBOLA = 'tombola';

    public const PESCA = 'pesca';

    public const TIPI = [self::LOTTERIA => 'Lotteria', self::TOMBOLA => 'Tombola', self::PESCA => 'Pesca o banco di beneficenza'];

    /** Limite in euro: biglietti emessi per la lotteria, premi per la tombola, ricavato per la pesca. */
    public const LIMITI = [self::LOTTERIA => 51645.69, self::TOMBOLA => 12911.42, self::PESCA => 51645.69];

    /** @api usata nelle viste */
    public const TERRITORIO = [
        self::LOTTERIA => 'I biglietti si vendono solo nella provincia.',
        self::TOMBOLA => 'Le cartelle si vendono solo nel comune dell\'estrazione e in quelli confinanti.',
        self::PESCA => 'I biglietti si vendono solo nel comune in cui si fa.',
    ];

    /** Giorni prima dell'estrazione entro cui comunicare a Prefetto e Sindaco. */
    public const GIORNI_COMUNICAZIONE = 30;

    /** Giorni che i Monopoli hanno per rispondere: passati quelli, il nulla osta si intende rilasciato (art. 39 c. 13-quinquies DL 269/2003). */
    public const GIORNI_MONOPOLI = 30;

    /** Giorni dopo l'estrazione per provare la consegna dei premi della tombola. */
    public const GIORNI_CONSEGNA = 30;

    /** Mesi dall'estrazione che la cauzione della tombola deve coprire. */
    public const MESI_CAUZIONE = 3;

    /** Documenti in PDF => tipi per cui servono. */
    public const DOCUMENTI = [
        'monopoli' => ['Comunicazione ai Monopoli', [self::LOTTERIA, self::TOMBOLA, self::PESCA]],
        'comunicazione' => ['Comunicazione a Prefetto e Sindaco', [self::LOTTERIA, self::TOMBOLA, self::PESCA]],
        'regolamento' => ['Regolamento', [self::LOTTERIA, self::TOMBOLA]],
        'avviso' => ['Avviso al pubblico', [self::LOTTERIA, self::TOMBOLA]],
        'verbale' => ['Verbale', [self::LOTTERIA, self::TOMBOLA, self::PESCA]],
    ];

    protected $table = 'manifestazioni_sorte';

    protected $fillable = [
        'associazione_id', 'raccolta_id', 'tipo', 'nome', 'estrazione_il', 'luogo', 'comune', 'finalita', 'biglietti', 'prezzo', 'serie',
        'esposizione', 'consegna', 'premi', 'blocchetti', 'cauzione_scade_il', 'monopoli_il', 'comunicata_il', 'invenduti', 'incaricato', 'premi_consegnati_il',
    ];

    /** premi: descrizione, valore, vincente; blocchetti: serie, dal, al, a_chi, resi. */
    protected function casts(): array
    {
        return [
            'estrazione_il' => 'datetime',
            'biglietti' => 'integer',
            'prezzo' => 'decimal:2',
            'premi' => 'array',
            'blocchetti' => 'array',
            'cauzione_scade_il' => 'date',
            'monopoli_il' => 'date',
            'comunicata_il' => 'date',
            'invenduti' => 'integer',
            'premi_consegnati_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<RaccoltaFondi, $this>
     */
    public function raccolta(): BelongsTo
    {
        return $this->belongsTo(RaccoltaFondi::class, 'raccolta_id');
    }

    public function comunicareEntro(): Carbon
    {
        return Carbon::instance($this->estrazione_il)->startOfDay()->subDays(self::GIORNI_COMUNICAZIONE);
    }

    /** In tempo per avere la risposta dei Monopoli prima di scrivere a Prefetto e Sindaco. */
    public function monopoliEntro(): Carbon
    {
        return $this->comunicareEntro()->subDays(self::GIORNI_MONOPOLI);
    }

    /** Solo la tombola ha un termine per provare la consegna dei premi. */
    public function consegnareEntro(): ?Carbon
    {
        return $this->tipo === self::TOMBOLA ? Carbon::instance($this->estrazione_il)->startOfDay()->addDays(self::GIORNI_CONSEGNA) : null;
    }

    public function valorePremi(): float
    {
        return array_sum(array_map(fn (array $p): int => ScorporoIva::inCentesimi((string) ($p['valore'] ?? 0)), $this->premi ?? [])) / 100;
    }

    /** @api usato nei documenti: con un valore mancante il totale resta da scrivere a mano */
    public function premiSenzaValore(): int
    {
        return count(array_filter($this->premi ?? [], fn (array $p): bool => blank($p['valore'] ?? null)));
    }

    /** Ricavato dei biglietti venduti, null se non si sa quanti sono. */
    public function ricavato(): ?float
    {
        $venduti = $this->venduti() ?? ($this->biglietti !== null && $this->invenduti !== null ? $this->biglietti - $this->invenduti : null);

        return $venduti === null || $this->prezzo === null ? null : $venduti * ScorporoIva::inCentesimi($this->prezzo) / 100;
    }

    /** Valore di tutti i biglietti emessi, null se mancano numero o prezzo. */
    public function valoreBiglietti(): ?float
    {
        return $this->biglietti === null || $this->prezzo === null ? null : $this->biglietti * ScorporoIva::inCentesimi($this->prezzo) / 100;
    }

    /** Biglietti venduti secondo il registro dei blocchetti, null se è vuoto. */
    public function venduti(): ?int
    {
        return blank($this->blocchetti) ? null : array_sum(array_map(fn (array $b): int => $b['al'] - $b['dal'] + 1 - ($b['resi'] ?? 0), $this->blocchetti));
    }

    /**
     * Cosa non va o manca, dal più grave.
     *
     * @return list<array{grave: bool, testo: string}>
     */
    public function avvisi(): array
    {
        $euro = fn (float $v): string => number_format($v, 2, ',', '.').' €';
        $limite = self::LIMITI[$this->tipo];
        // Lotteria: conta quanto si emette. Pesca: quanto si incassa
        $valore = match ($this->tipo) {
            self::TOMBOLA => $this->valorePremi(),
            self::PESCA => $this->ricavato(),
            default => $this->valoreBiglietti(),
        };
        $cosa = [self::TOMBOLA => 'I premi valgono', self::PESCA => 'Il ricavato è'][$this->tipo] ?? 'I biglietti valgono';
        $oggi = now('Europe/Rome')->toDateString();
        $avvisi = [];

        if ($valore !== null && $valore > $limite) {
            $avvisi[] = ['grave' => true, 'testo' => $cosa.' '.$euro($valore).': il limite è '.$euro($limite).'.'];
        } elseif ($this->tipo === self::PESCA && $valore === null && $this->valoreBiglietti() > $limite) {
            $avvisi[] = ['grave' => false, 'testo' => 'Se vendi tutti i biglietti incassi '.$euro((float) $this->valoreBiglietti()).': il ricavato può arrivare a '.$euro($limite).'.'];
        }
        if ($this->tipo === self::TOMBOLA && $this->premiSenzaValore() > 0) {
            $avvisi[] = ['grave' => false, 'testo' => 'Scrivi il valore di tutti i premi: serve per il limite e per la cauzione.'];
        }
        $avvisi = [...$avvisi, ...$this->avvisiMonopoli($oggi)];
        if ($this->comunicata_il === null && $this->estrazione_il->toDateString() >= $oggi) {
            $entro = $this->comunicareEntro();
            $avvisi[] = $entro->toDateString() < $oggi
                ? ['grave' => true, 'testo' => 'Mancano meno di '.self::GIORNI_COMUNICAZIONE.' giorni e la comunicazione a Prefetto e Sindaco non risulta fatta: andava mandata entro il '.$entro->format('d/m/Y').'. Sposta la data.']
                : ['grave' => false, 'testo' => 'Manda la comunicazione a Prefetto e Sindaco entro il '.$entro->format('d/m/Y').'.'];
        } elseif ($this->comunicata_il !== null && $this->comunicata_il->toDateString() > $this->comunicareEntro()->toDateString()) {
            $avvisi[] = ['grave' => true, 'testo' => 'La comunicazione è partita dopo il termine del '.$this->comunicareEntro()->format('d/m/Y').'.'];
        }
        if ($this->tipo === self::TOMBOLA) {
            $minima = Carbon::instance($this->estrazione_il)->startOfDay()->addMonthsNoOverflow(self::MESI_CAUZIONE);
            if ($this->cauzione_scade_il === null) {
                $avvisi[] = ['grave' => false, 'testo' => 'Serve una cauzione a favore del Comune pari al valore dei premi ('.$euro($this->valorePremi()).'), valida almeno fino al '.$minima->format('d/m/Y').'.'];
            } elseif ($this->cauzione_scade_il->toDateString() < $minima->toDateString()) {
                $avvisi[] = ['grave' => true, 'testo' => 'La cauzione scade troppo presto: deve valere almeno fino al '.$minima->format('d/m/Y').'.'];
            }
        }
        $manca = array_keys(array_filter([
            'i premi' => $this->tipo !== self::PESCA && blank($this->premi),
            'il numero dei biglietti' => $this->tipo !== self::TOMBOLA && $this->biglietti === null,
            'il prezzo' => $this->prezzo === null,
            'dove si vedono i premi' => $this->tipo === self::LOTTERIA && blank($this->esposizione),
            'dove e quando si consegnano i premi' => $this->tipo === self::LOTTERIA && blank($this->consegna),
        ]));
        if ($manca !== []) {
            $avvisi[] = ['grave' => false, 'testo' => 'Per i documenti manca: '.implode(', ', $manca).'.'];
        }

        return $avvisi;
    }

    /**
     * I Monopoli vanno avvisati prima di Prefetto e Sindaco e hanno trenta giorni per rispondere.
     *
     * @return list<array{grave: bool, testo: string}>
     */
    private function avvisiMonopoli(string $oggi): array
    {
        if ($this->monopoli_il === null) {
            if ($this->estrazione_il->toDateString() < $oggi) {
                return [];
            }
            $entro = $this->monopoliEntro()->toDateString() < $oggi ? 'subito' : 'entro il '.$this->monopoliEntro()->format('d/m/Y');

            return [['grave' => $this->comunicata_il !== null, 'testo' => "Manda la comunicazione all'ufficio dei Monopoli {$entro}: va fatta prima di quella a Prefetto e Sindaco. Se in trenta giorni non risponde, il nulla osta si intende rilasciato."]];
        }
        $avvisi = [];
        if ($this->comunicata_il !== null && $this->comunicata_il->lt($this->monopoli_il)) {
            $avvisi[] = ['grave' => true, 'testo' => 'La comunicazione a Prefetto e Sindaco risulta partita prima di quella ai Monopoli.'];
        }
        $silenzio = Carbon::instance($this->monopoli_il)->addDays(self::GIORNI_MONOPOLI);
        if ($silenzio->toDateString() >= $this->estrazione_il->toDateString()) {
            $avvisi[] = ['grave' => true, 'testo' => 'I Monopoli possono rispondere fino al '.$silenzio->format('d/m/Y').': senza una loro risposta prima, sposta la data.'];
        }

        return $avvisi;
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $voci = [];
        foreach (self::query()->get() as $m) {
            if ($m->monopoli_il === null) {
                $voci[] = ['Comunicazione ai Monopoli', $m->monopoliEntro(), $m];
            }
            if ($m->comunicata_il === null) {
                $voci[] = ['Comunicazione a Prefetto e Sindaco', $m->comunicareEntro(), $m];
            }
            $consegna = $m->consegnareEntro();
            if ($consegna !== null && $m->premi_consegnati_il === null) {
                $voci[] = ['Prova della consegna dei premi al Comune', $consegna, $m];
            }
        }

        return array_values(array_map(
            fn (array $v): array => ['titolo' => $v[0], 'dettaglio' => $v[2]->nome, 'data' => $v[1], 'url' => route('sorte.show', $v[2])],
            array_filter($voci, fn (array $v): bool => $v[1]->betweenIncluded(Carbon::parse($dal)->startOfDay(), Carbon::parse($al)->endOfDay())),
        ));
    }
}
