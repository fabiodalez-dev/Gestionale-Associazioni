<?php

namespace App\Services\Economia;

use App\Models\Movimento;
use App\Settings\AsdFiscoSettings;
use App\Support\ScorporoIva;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Riepilogo IVA della prima nota in un periodo (modalità ASD/SSD, issue
 * #83): IVA sulle vendite (entrate commerciali), IVA sugli acquisti e quota
 * detraibile, saldo del periodo e per mese o trimestre, imponibile e
 * imposta per aliquota o codice di esenzione.
 *
 * Legge l'istantanea salvata sui movimenti (IvaMovimento), non le
 * categorie di oggi. Somme in centesimi interi. Il saldo presuppone il
 * regime IVA ordinario: non è una liquidazione e non vale per il regime
 * forfettario della L. 398/1991.
 */
class RiepilogoIva
{
    public const PER_MESE = 'mese';

    public const PER_TRIMESTRE = 'trimestre';

    /** @var Collection<int, Movimento>|null */
    private ?Collection $movimenti = null;

    public function __construct(
        public readonly CarbonImmutable $dal,
        public readonly CarbonImmutable $al,
    ) {}

    /**
     * IVA sulle vendite, sugli acquisti, detraibile e indetraibile, saldo
     * (positivo = a debito).
     *
     * @return array{iva_vendite: float, iva_acquisti: float, iva_detraibile: float, iva_indetraibile: float, saldo: float}
     */
    public function saldo(): array
    {
        return self::saldoDi($this->conIva());
    }

    /**
     * Saldo per mese o trimestre del periodo, anche quelli senza movimenti.
     *
     * @return list<array{etichetta: string, dal: CarbonImmutable, al: CarbonImmutable, iva_vendite: float, iva_acquisti: float, iva_detraibile: float, iva_indetraibile: float, saldo: float}>
     */
    public function perPeriodo(string $per = self::PER_TRIMESTRE): array
    {
        $mesi = $per === self::PER_MESE ? 1 : 3;
        $inizio = $per === self::PER_MESE
            ? $this->dal->startOfMonth()
            : $this->dal->startOfQuarter();

        $righe = [];
        for ($dal = $inizio; $dal->lte($this->al); $dal = $dal->addMonthsNoOverflow($mesi)) {
            $al = $dal->addMonthsNoOverflow($mesi)->subDay();
            $movimenti = $this->conIva()->filter(fn (Movimento $m) => $m->data->toDateString() >= $dal->toDateString()
                && $m->data->toDateString() <= $al->toDateString());

            $righe[] = [
                'etichetta' => $per === self::PER_MESE
                    ? ucfirst($dal->locale('it')->translatedFormat('F Y'))
                    : $dal->quarter.'° trimestre '.$dal->year,
                'dal' => $dal->max($this->dal),
                'al' => $al->min($this->al),
            ] + self::saldoDi($movimenti);
        }

        return $righe;
    }

    /**
     * Movimenti con IVA raggruppati per tipo e trattamento (vendite prima
     * degli acquisti, aliquote dalla più alta, poi i codici di esenzione).
     *
     * @return list<array{tipo: string, trattamento: string, natura_iva: string|null, numero: int, lordo: float, imponibile: float, imposta: float, imposta_detraibile: float}>
     */
    public function perAliquota(): array
    {
        $righe = [];
        $ordine = [];

        foreach ($this->conIva()->groupBy(fn (Movimento $m) => $m->tipo.'|'.$m->etichettaIva()) as $gruppo) {
            /** @var Movimento $primo */
            $primo = $gruppo->first();

            $righe[] = [
                'tipo' => (string) $primo->tipo,
                'trattamento' => $primo->etichettaIva(),
                'natura_iva' => $primo->natura_iva,
                'numero' => $gruppo->count(),
                'lordo' => self::somma($gruppo, 'importo') / 100.0,
                'imponibile' => self::somma($gruppo, 'imponibile') / 100.0,
                'imposta' => self::somma($gruppo, 'imposta') / 100.0,
                'imposta_detraibile' => self::somma($gruppo, 'imposta_detraibile') / 100.0,
            ];
            $ordine[] = [$primo->tipo, $primo->natura_iva !== null, -(float) $primo->aliquota_iva, $primo->etichettaIva()];
        }

        array_multisort($ordine, $righe);

        return $righe;
    }

    /**
     * Movimenti commerciali del periodo senza IVA calcolata: registrati
     * prima dell'attivazione dell'IVA o della modalità, o prima di questa
     * versione. Non entrano nel saldo.
     */
    public function commercialiSenzaIva(): int
    {
        return $this->movimenti()
            ->filter(fn (Movimento $m) => ! $m->haIva() && $m->naturaEffettiva() === AsdFiscoSettings::NATURA_COMMERCIALE)
            ->count();
    }

    /**
     * I movimenti che entrano nel riepilogo, in ordine di data.
     *
     * @return Collection<int, Movimento>
     */
    public function conIva(): Collection
    {
        return $this->movimenti()->filter(fn (Movimento $m) => $m->haIva());
    }

    /**
     * Movimenti del periodo (tenant corrente, perimetro delle sedi).
     *
     * @return Collection<int, Movimento>
     */
    private function movimenti(): Collection
    {
        return $this->movimenti ??= Movimento::query()
            ->with('categoria')
            ->delPeriodo($this->dal->toDateString(), $this->al->toDateString())
            ->orderBy('data')
            ->get();
    }

    /**
     * @param  Collection<int, Movimento>  $movimenti
     * @return array{iva_vendite: float, iva_acquisti: float, iva_detraibile: float, iva_indetraibile: float, saldo: float}
     */
    private static function saldoDi(Collection $movimenti): array
    {
        $vendite = self::somma($movimenti->where('tipo', Movimento::TIPO_ENTRATA), 'imposta');
        $acquisti = $movimenti->where('tipo', Movimento::TIPO_USCITA);
        $ivaAcquisti = self::somma($acquisti, 'imposta');
        $detraibile = self::somma($acquisti, 'imposta_detraibile');

        return [
            'iva_vendite' => $vendite / 100.0,
            'iva_acquisti' => $ivaAcquisti / 100.0,
            'iva_detraibile' => $detraibile / 100.0,
            'iva_indetraibile' => ($ivaAcquisti - $detraibile) / 100.0,
            'saldo' => ($vendite - $detraibile) / 100.0,
        ];
    }

    /**
     * Somma in centesimi di una colonna decimale.
     *
     * @param  Collection<int, Movimento>  $movimenti
     */
    private static function somma(Collection $movimenti, string $colonna): int
    {
        return (int) $movimenti->sum(fn (Movimento $m) => ScorporoIva::inCentesimi($m->{$colonna}));
    }
}
