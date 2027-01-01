<?php

namespace App\Services\Economia;

use App\Models\ContributoCinquePerMille;
use App\Models\Movimento;
use App\Models\SpesaBando;
use App\Models\SpesaCinquePerMille;
use App\Support\OraItaliana;
use App\Support\ScorporoIva;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rendiconto del cinque per mille: spese per macrovoce (modello A, e B per
 * l'accantonamento), controlli prima della redazione e imputazione delle
 * uscite di prima nota. Somme in centesimi interi.
 */
class RendicontoCinquePerMille
{
    /** @var Collection<int, SpesaCinquePerMille> */
    public readonly Collection $spese;

    public function __construct(public readonly ContributoCinquePerMille $contributo)
    {
        $this->spese = $contributo->spese()->with('movimento')->get()
            ->sortBy(fn (SpesaCinquePerMille $s) => [$s->macrovoce, $s->movimento?->data?->toDateString()])
            ->values();
    }

    /**
     * Totale per macrovoce del modello A o, per l'accantonamento, del B.
     *
     * @return array<int|string, float> PHP converte in interi le chiavi "1", "2" e "3"
     */
    public function perMacrovoce(bool $daAccantonamento = false): array
    {
        $totali = [];
        foreach (array_keys(ContributoCinquePerMille::MACROVOCI) as $macrovoce) {
            $totali[$macrovoce] = $this->somma($daAccantonamento, (string) $macrovoce) / 100.0;
        }

        return $totali;
    }

    /** Totale del modello A: spese dei 12 mesi più accantonamento. */
    public function totale(): float
    {
        return ($this->somma(false) + $this->accantonato()) / 100.0;
    }

    /** Quota del contributo non ancora spesa né accantonata. */
    public function daGiustificare(): float
    {
        return (ScorporoIva::inCentesimi($this->contributo->importo) - $this->somma(false) - $this->accantonato()) / 100.0;
    }

    /** Quota accantonata non ancora spesa. */
    public function residuoAccantonamento(): float
    {
        return ($this->accantonato() - $this->somma(true)) / 100.0;
    }

    /**
     * Cosa manca o non torna prima di firmare il rendiconto.
     *
     * @return list<string>
     */
    public function avvisi(): array
    {
        $euro = fn (float $valore) => number_format(abs($valore), 2, ',', '.').' €';
        $avvisi = [];

        if ($this->daGiustificare() > 0) {
            $avvisi[] = 'Restano '.$euro($this->daGiustificare()).' da giustificare con spese o da accantonare.';
        } elseif ($this->daGiustificare() < 0) {
            $avvisi[] = 'Spese e accantonamento superano il contributo di '.$euro($this->daGiustificare()).'.';
        }
        if ($this->accantonato() > 0 && (blank($this->contributo->delibera) || blank($this->contributo->finalita_accantonamento))) {
            $avvisi[] = "L'accantonamento richiede una delibera preventiva dell'organo competente e la finalità.";
        }
        if ($this->residuoAccantonamento() < 0) {
            $avvisi[] = "Le spese dell'accantonamento lo superano di ".$euro($this->residuoAccantonamento()).'.';
        } elseif ($this->residuoAccantonamento() > 0 && $this->contributo->periodo(true)[1]->isBefore(OraItaliana::giorno())) {
            $avvisi[] = "Dell'accantonamento restano ".$euro($this->residuoAccantonamento()).' non spesi, e il termine è passato il '.$this->contributo->periodo(true)[1]->format('d/m/Y').'.';
        }
        if (blank($this->contributo->relazione)) {
            $avvisi[] = 'Manca la relazione illustrativa.';
        }

        // La prima nota o le date del contributo possono cambiare dopo
        // l'imputazione: si ricontrolla ogni spesa
        foreach ($this->spese as $spesa) {
            $movimento = $spesa->movimento;
            if ($movimento === null || ($errore = $this->nonAmmessa($movimento, $spesa->macrovoce, $spesa->da_accantonamento)) !== null) {
                $avvisi[] = 'Spesa da rivedere, '.($movimento->descrizione ?? 'movimento non trovato').': '.($errore ?? 'non è più in prima nota.');
            } elseif (self::residuo($movimento) < 0) {
                $avvisi[] = 'Spesa da rivedere, '.$movimento->descrizione.': è imputata per più del suo importo.';
            }
        }

        return $avvisi;
    }

    /**
     * Imputa al contributo un'uscita, per intero o in parte.
     *
     * @param  array{movimento_id: string, macrovoce: string, importo_spesa?: string|null, descrizione?: string|null, da_accantonamento?: bool}  $dati
     *
     * @throws ValidationException
     */
    public function imputa(array $dati): void
    {
        DB::transaction(function () use ($dati): void {
            // Il blocco evita che due imputazioni insieme superino l'importo
            $movimento = Movimento::query()->lockForUpdate()->find($dati['movimento_id'])
                ?? throw ValidationException::withMessages(['movimento_id' => 'Movimento non trovato.']);
            $daAccantonamento = (bool) ($dati['da_accantonamento'] ?? false);

            if (($errore = $this->nonAmmessa($movimento, $dati['macrovoce'], $daAccantonamento)) !== null) {
                throw ValidationException::withMessages(['movimento_id' => ucfirst($errore)]);
            }

            $residuo = self::residuo($movimento);
            $importo = filled($dati['importo_spesa'] ?? null) ? ScorporoIva::inCentesimi($dati['importo_spesa']) : $residuo;
            if ($importo <= 0 || $importo > $residuo) {
                throw ValidationException::withMessages([
                    'importo_spesa' => 'Di questo movimento si possono ancora imputare '.number_format(max(0, $residuo) / 100, 2, ',', '.').' €.',
                ]);
            }

            $this->contributo->spese()->create([
                'associazione_id' => $this->contributo->associazione_id,
                'movimento_id' => $movimento->id,
                'macrovoce' => $dati['macrovoce'],
                'importo' => $importo / 100,
                'descrizione' => $dati['descrizione'] ?? null,
                'da_accantonamento' => $daAccantonamento,
            ]);
        });
    }

    /**
     * Uscite del periodo ancora imputabili, con il residuo in euro.
     *
     * @return list<array{movimento: Movimento, residuo: float}>
     */
    public function candidati(): array
    {
        [$dal, $al] = $this->contributo->periodo($this->accantonato() > 0);

        $movimenti = Movimento::query()->uscite()->delPeriodo($dal, $al)->orderBy('data')->get();
        // Una somma per tabella, non una per movimento
        $somme = fn (Builder $spese) => $spese->whereIn('movimento_id', $movimenti->modelKeys())
            ->groupBy('movimento_id')->selectRaw('movimento_id, SUM(importo) as totale')->pluck('totale', 'movimento_id');
        [$cinquePerMille, $bandi] = [$somme(SpesaCinquePerMille::query()), $somme(SpesaBando::query())];

        $righe = [];
        foreach ($movimenti as $movimento) {
            $residuo = self::residuo($movimento, ScorporoIva::inCentesimi($cinquePerMille[$movimento->id] ?? 0) + ScorporoIva::inCentesimi($bandi[$movimento->id] ?? 0));
            if ($residuo > 0) {
                $righe[] = ['movimento' => $movimento, 'residuo' => $residuo / 100.0];
            }
        }

        return $righe;
    }

    private function nonAmmessa(Movimento $movimento, string $macrovoce, bool $daAccantonamento): ?string
    {
        [$dal, $al] = $this->contributo->periodo($daAccantonamento);
        $data = $movimento->data->toDateString();

        return match (true) {
            $movimento->tipo !== Movimento::TIPO_USCITA => 'si imputano solo le uscite.',
            $daAccantonamento && $this->accantonato() === 0 => 'questo contributo non ha un accantonamento.',
            $data < $dal->toDateString() || $data > $al->toDateString() => 'la data è fuori dal periodo ammesso ('.$dal->format('d/m/Y').' - '.$al->format('d/m/Y').').',
            in_array($macrovoce, ContributoCinquePerMille::SOLO_TRACCIABILI, true) && str_contains(mb_strtolower((string) $movimento->metodo), 'contant') => 'le erogazioni ad altri enti non si pagano in contanti.',
            default => null,
        };
    }

    /**
     * Centesimi ancora imputabili di un'uscita, su tutti i contributi e i bandi. L'IVA
     * detraibile si recupera, quindi non è una spesa.
     */
    private static function residuo(Movimento $movimento, ?int $imputato = null): int
    {
        return ScorporoIva::inCentesimi($movimento->importo)
            - ScorporoIva::inCentesimi($movimento->imposta_detraibile)
            - ($imputato ?? ScorporoIva::inCentesimi((string) SpesaCinquePerMille::query()->where('movimento_id', $movimento->id)->sum('importo'))
                + ScorporoIva::inCentesimi((string) SpesaBando::query()->where('movimento_id', $movimento->id)->sum('importo')));
    }

    private function accantonato(): int
    {
        return ScorporoIva::inCentesimi($this->contributo->accantonamento);
    }

    private function somma(bool $daAccantonamento, ?string $macrovoce = null): int
    {
        return (int) $this->spese
            ->filter(fn (SpesaCinquePerMille $s) => $s->da_accantonamento === $daAccantonamento && ($macrovoce === null || $s->macrovoce === $macrovoce))
            ->sum(fn (SpesaCinquePerMille $s) => ScorporoIva::inCentesimi($s->importo));
    }
}
