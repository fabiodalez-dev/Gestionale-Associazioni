<?php

namespace App\Services\Economia;

use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Riepilogo delle attività istituzionali e commerciali in un periodo
 * (#114): entrate e uscite divise per natura e, per le commerciali,
 * imponibile e IVA per aliquota o codice di esenzione, IVA a debito sulle
 * vendite e IVA detraibile sugli acquisti.
 *
 * Legge i dati fiscali salvati sui movimenti (istantanea), non quelli
 * attuali delle categorie. I movimenti senza categoria contano come
 * istituzionali. Somme in centesimi interi, nessun errore di arrotondamento.
 * Il riepilogo è un aiuto: non sostituisce la liquidazione IVA.
 */
class RiepilogoIva
{
    /** @var Collection<int, Movimento>|null */
    private ?Collection $movimenti = null;

    public function __construct(
        public readonly CarbonImmutable $dal,
        public readonly CarbonImmutable $al,
    ) {}

    /**
     * Totali lordi per tipo e natura.
     *
     * @return array{entrate: array{istituzionale: float, commerciale: float, totale: float}, uscite: array{istituzionale: float, commerciale: float, totale: float}}
     */
    public function totaliPerNatura(): array
    {
        $totali = [];

        foreach ([Movimento::TIPO_ENTRATA => 'entrate', Movimento::TIPO_USCITA => 'uscite'] as $tipo => $chiave) {
            $delTipo = $this->movimenti()->where('tipo', $tipo);
            $commerciale = self::somma($delTipo->filter(fn (Movimento $m) => $m->isCommerciale()), 'importo');
            $totale = self::somma($delTipo, 'importo');

            $totali[$chiave] = [
                'istituzionale' => round($totale - $commerciale, 2),
                'commerciale' => $commerciale,
                'totale' => $totale,
            ];
        }

        return $totali;
    }

    /**
     * Movimenti commerciali raggruppati per tipo e trattamento IVA
     * (aliquote dalla più alta, poi i codici di esenzione).
     *
     * @return list<array{tipo: string, trattamento: string, aliquota: float, natura_iva: string|null, numero: int, lordo: float, imponibile: float, iva: float, iva_detraibile: float}>
     */
    public function perAliquota(): array
    {
        $righe = [];

        $gruppi = $this->movimenti()
            ->filter(fn (Movimento $m) => $m->isCommerciale())
            ->groupBy(fn (Movimento $m) => $m->tipo.'|'.$m->etichettaIva());

        foreach ($gruppi as $gruppo) {
            /** @var Movimento $primo */
            $primo = $gruppo->first();

            $righe[] = [
                'tipo' => (string) $primo->tipo,
                'trattamento' => $primo->etichettaIva(),
                'aliquota' => (float) $primo->aliquota_iva,
                'natura_iva' => $primo->natura_iva,
                'numero' => $gruppo->count(),
                'lordo' => self::somma($gruppo, 'importo'),
                'imponibile' => self::somma($gruppo, 'imponibile'),
                'iva' => self::somma($gruppo, 'iva'),
                'iva_detraibile' => self::somma($gruppo, 'iva_detraibile'),
            ];
        }

        // Vendite prima degli acquisti; aliquote dalla più alta, poi i codici di esenzione
        usort($righe, fn (array $a, array $b) => [$a['tipo'], $a['natura_iva'] !== null, -$a['aliquota'], $a['trattamento']]
            <=> [$b['tipo'], $b['natura_iva'] !== null, -$b['aliquota'], $b['trattamento']]);

        return $righe;
    }

    /**
     * IVA a debito (vendite), IVA sugli acquisti, quota detraibile e
     * indetraibile, saldo (positivo = a debito).
     *
     * @return array{iva_vendite: float, iva_acquisti: float, iva_detraibile: float, iva_indetraibile: float, saldo: float}
     */
    public function saldoIva(): array
    {
        $commerciali = $this->movimenti()->filter(fn (Movimento $m) => $m->isCommerciale());
        $vendite = self::somma($commerciali->where('tipo', Movimento::TIPO_ENTRATA), 'iva');
        $acquisti = $commerciali->where('tipo', Movimento::TIPO_USCITA);
        $ivaAcquisti = self::somma($acquisti, 'iva');
        $detraibile = self::somma($acquisti, 'iva_detraibile');

        return [
            'iva_vendite' => $vendite,
            'iva_acquisti' => $ivaAcquisti,
            'iva_detraibile' => $detraibile,
            'iva_indetraibile' => round($ivaAcquisti - $detraibile, 2),
            'saldo' => round($vendite - $detraibile, 2),
        ];
    }

    /**
     * Movimenti del periodo (tenant corrente, perimetro delle sedi
     * dell'utente), ordinati per data.
     *
     * @return Collection<int, Movimento>
     */
    public function movimenti(): Collection
    {
        return $this->movimenti ??= Movimento::query()
            ->with('categoria')
            ->delPeriodo($this->dal->toDateString(), $this->al->toDateString())
            ->orderBy('data')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Somma in centesimi di una colonna decimale.
     *
     * @param  Collection<int, Movimento>  $movimenti
     */
    private static function somma(Collection $movimenti, string $colonna): float
    {
        $centesimi = $movimenti->sum(fn (Movimento $m) => (int) round((float) $m->{$colonna} * 100));

        return $centesimi / 100;
    }

    /**
     * Etichetta leggibile della natura di un movimento.
     */
    public static function etichettaNatura(?string $natura): string
    {
        return $natura === CategoriaMovimento::NATURA_COMMERCIALE ? 'Commerciale' : 'Istituzionale';
    }
}
