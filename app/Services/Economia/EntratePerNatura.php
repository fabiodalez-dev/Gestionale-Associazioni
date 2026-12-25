<?php

namespace App\Services\Economia;

use App\Models\CategoriaMovimento;
use App\Models\FatturaEmessa;
use App\Models\Movimento;
use App\Settings\AsdFiscoSettings;
use App\Support\ScorporoIva;
use App\Support\VociRendiconto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Entrate di un periodo divise fra commerciali e istituzionali, per i
 * controlli fiscali. Contano gli incassi della prima nota, senza l'IVA
 * quando la indica il movimento o la sua fattura, senza giroconti, prestiti e
 * disinvestimenti.
 *
 * Una categoria nasce istituzionale: finché nessuno sceglie la sua natura le
 * entrate restano 'da assegnare' e non contano da nessuna parte.
 */
class EntratePerNatura
{
    public readonly float $commerciali;

    public readonly float $istituzionali;

    public readonly float $daAssegnare;

    /** Movimenti senza una natura scelta. */
    public readonly int $numeroDaAssegnare;

    /** @var array<string, float> mese (2026-01) => entrate commerciali */
    public readonly array $mesi;

    public function __construct(string $dal, string $al)
    {
        $righe = Movimento::query()->where('movimenti.tipo', Movimento::TIPO_ENTRATA)->delPeriodo($dal, $al)
            ->leftJoin('categorie_movimento', 'categorie_movimento.id', '=', 'movimenti.categoria_id')
            ->leftJoin('fatture_emesse', fn (JoinClause $j) => $j->on('fatture_emesse.id', '=', 'movimenti.origine_id')
                ->where('movimenti.origine_type', (new FatturaEmessa)->getMorphClass()))
            ->where(self::contate(...))
            ->selectRaw('movimenti.data as giorno, movimenti.natura as sua, categorie_movimento.natura as di_categoria, categorie_movimento.natura_scelta as scelta')
            // Con la scissione dei pagamenti l'incasso della fattura è già senza IVA
            ->selectRaw("SUM(COALESCE(movimenti.imponibile, CASE WHEN fatture_emesse.totale > 0 AND fatture_emesse.esigibilita <> 'S'
                THEN ROUND(movimenti.importo * fatture_emesse.imponibile / fatture_emesse.totale, 2) ELSE movimenti.importo END)) as totale, COUNT(*) as numero")
            ->groupBy('movimenti.data', 'movimenti.natura', 'categorie_movimento.natura', 'categorie_movimento.natura_scelta')
            ->orderBy('movimenti.data')
            ->toBase()->get();

        $somme = [AsdFiscoSettings::NATURA_COMMERCIALE => 0, AsdFiscoSettings::NATURA_ISTITUZIONALE => 0, '' => 0];
        $mesi = [];
        $numero = 0;
        foreach ($righe as $riga) {
            $scelta = $riga->di_categoria === AsdFiscoSettings::NATURA_COMMERCIALE || $riga->scelta;
            $natura = $riga->sua ?? ($scelta ? $riga->di_categoria : '');
            $centesimi = ScorporoIva::inCentesimi((string) $riga->totale);
            $somme[$natura] += $centesimi;
            if ($natura === '') {
                $numero += (int) $riga->numero;
            } elseif ($natura === AsdFiscoSettings::NATURA_COMMERCIALE) {
                $mese = substr((string) $riga->giorno, 0, 7);
                $mesi[$mese] = ($mesi[$mese] ?? 0) + $centesimi;
            }
        }

        $this->commerciali = $somme[AsdFiscoSettings::NATURA_COMMERCIALE] / 100.0;
        $this->istituzionali = $somme[AsdFiscoSettings::NATURA_ISTITUZIONALE] / 100.0;
        $this->daAssegnare = $somme[''] / 100.0;
        $this->numeroDaAssegnare = $numero;
        $this->mesi = array_map(fn (int $c): float => $c / 100.0, $mesi);
    }

    /**
     * Entrate che non seguono la natura della loro categoria, perché ne hanno
     * una propria: dal corso, dal piano, dalla quota o dal movimento.
     *
     * @return array<string, array<string, float>> categoria => natura => importo registrato
     */
    public static function conNaturaPropria(string $dal, string $al): array
    {
        $somme = [];
        foreach (Movimento::query()->where('movimenti.tipo', Movimento::TIPO_ENTRATA)->delPeriodo($dal, $al)
            ->join('categorie_movimento', 'categorie_movimento.id', '=', 'movimenti.categoria_id')
            ->where(self::contate(...))->whereNotNull('movimenti.natura')
            ->selectRaw('movimenti.categoria_id as categoria, movimenti.natura as sua, SUM(movimenti.importo) as totale')
            ->groupBy('movimenti.categoria_id', 'movimenti.natura')->toBase()->get() as $riga) {
            $somme[(string) $riga->categoria][(string) $riga->sua] = (float) $riga->totale;
        }
        foreach (CategoriaMovimento::query()->whereKey(array_keys($somme))->get() as $categoria) {
            if ($categoria->naturaAssegnata()) {
                unset($somme[$categoria->id][$categoria->natura]);
            }
        }

        return array_filter($somme);
    }

    /**
     * Giroconti e investimenti restano fuori da tutti i controlli.
     *
     * @param  Builder<Movimento>  $q
     */
    private static function contate(Builder $q): void
    {
        $q->whereNull('categorie_movimento.voce_rendiconto')
            ->orWhere(fn (Builder $v) => $v->where('categorie_movimento.voce_rendiconto', '!=', VociRendiconto::ESCLUSA)
                ->where('categorie_movimento.voce_rendiconto', 'not like', VociRendiconto::INVESTIMENTI.'.%'));
    }
}
