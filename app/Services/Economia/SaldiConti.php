<?php

namespace App\Services\Economia;

use App\Models\Conto;
use App\Models\Giroconto;
use App\Models\Movimento;
use App\Support\PerimetroSedi;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Saldo di un conto a un giorno: saldo iniziale, più entrate e giroconti
 * ricevuti, meno uscite e giroconti fatti, dalla data del saldo iniziale.
 */
class SaldiConti
{
    /** Saldo a fine giornata, null se il conto parte dopo. */
    public function al(Conto $conto, \DateTimeInterface|string $giorno): ?float
    {
        $giorno = is_string($giorno) ? $giorno : $giorno->format('Y-m-d');
        if ($conto->saldo_dal->toDateString() > $giorno) {
            return null;
        }
        $dal = $conto->saldo_dal->toDateString();
        $movimenti = $conto->movimenti()->whereDate('data', '>=', $dal)->whereDate('data', '<=', $giorno)
            ->selectRaw('SUM(CASE WHEN tipo = ? THEN importo ELSE -importo END) as saldo', [Movimento::TIPO_ENTRATA])->toBase()->value('saldo');
        $giro = fn (string $colonna) => (float) Giroconto::query()->where($colonna, $conto->id)
            ->whereDate('data', '>=', $dal)->whereDate('data', '<=', $giorno)->sum('importo');

        return round((float) $conto->saldo_iniziale + (float) $movimenti + $giro('a_conto_id') - $giro('da_conto_id'), 2);
    }

    /**
     * Righe del periodo, dalla più vecchia, con il saldo dopo ognuna.
     *
     * @return array{iniziale: float, righe: list<array{data: CarbonInterface, descrizione: string, importo: float, saldo: float, giroconto: Giroconto|null}>, finale: float}
     */
    public function estratto(Conto $conto, string $dal, string $al): array
    {
        $dal = max($dal, $conto->saldo_dal->toDateString());
        $iniziale = $this->al($conto, Carbon::parse($dal)->subDay()) ?? (float) $conto->saldo_iniziale;

        // Il saldo è uno solo, ma di che si tratta lo legge chi vede quella sede
        $sedi = PerimetroSedi::sedi();
        $visibile = fn (Movimento $m): bool => $sedi === null || $m->sede_id === null || in_array($m->sede_id, $sedi, true);
        $righe = $conto->movimenti()->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al)->get()->toBase()
            ->map(fn (Movimento $m) => ['data' => $m->data, 'creato' => $m->created_at, 'descrizione' => $visibile($m) ? ($m->descrizione ?: 'Movimento senza descrizione') : 'Movimento di un\'altra sede', 'importo' => $m->importoConSegno(), 'giroconto' => null]);
        $giroconti = Giroconto::query()->with(['da' => fn ($q) => $q->withoutGlobalScope('sede'), 'a' => fn ($q) => $q->withoutGlobalScope('sede')])
            ->where(fn ($q) => $q->where('da_conto_id', $conto->id)->orWhere('a_conto_id', $conto->id))
            ->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al)->get()->toBase()
            ->map(function (Giroconto $g) use ($conto): array {
                $esce = $g->da_conto_id === $conto->id;

                return ['data' => $g->data, 'creato' => $g->created_at, 'importo' => $esce ? -(float) $g->importo : (float) $g->importo, 'giroconto' => $g,
                    'descrizione' => 'Giroconto '.($esce ? 'verso '.$g->a?->nome : 'da '.$g->da?->nome).(filled($g->descrizione) ? ': '.$g->descrizione : '')];
            });

        $saldo = $iniziale;
        $esito = [];
        foreach ($righe->concat($giroconti)->sortBy([['data', 'asc'], ['creato', 'asc']]) as $riga) {
            $saldo = round($saldo + $riga['importo'], 2);
            $esito[] = ['data' => $riga['data'], 'descrizione' => $riga['descrizione'], 'importo' => $riga['importo'], 'saldo' => $saldo, 'giroconto' => $riga['giroconto']];
        }

        return ['iniziale' => $iniziale, 'righe' => $esito, 'finale' => $saldo];
    }

    /**
     * Totali da proporre nel rendiconto: contanti e tutto il resto. Null
     * finché non c'è un conto di quel genere che copra il giorno.
     *
     * @return array{cassa: float|null, banca: float|null}
     */
    public function perRendiconto(string $giorno): array
    {
        /** @var Collection<int, Conto> $conti */
        $conti = Conto::query()->get();
        $somma = function (bool $cassa) use ($conti, $giorno): ?float {
            $saldi = $conti->filter(fn (Conto $c) => ($c->tipo === Conto::CASSA) === $cassa)
                ->map(fn (Conto $c) => $this->al($c, $giorno))->filter(fn (?float $s) => $s !== null);

            return $saldi->isEmpty() ? null : round((float) $saldi->sum(), 2);
        };

        return ['cassa' => $somma(true), 'banca' => $somma(false)];
    }

    /**
     * Conti attivi che partono dopo il giorno: il totale proposto non li conta.
     *
     * @return array{cassa: list<string>, banca: list<string>}
     */
    public function fuoriDalRendiconto(string $giorno): array
    {
        $conti = Conto::query()->where('attivo', true)->whereDate('saldo_dal', '>', $giorno)->orderBy('nome')->get();
        $nomi = fn (bool $cassa): array => array_values($conti->filter(fn (Conto $c) => ($c->tipo === Conto::CASSA) === $cassa)->map(fn (Conto $c) => $c->nome)->all());

        return ['cassa' => $nomi(true), 'banca' => $nomi(false)];
    }
}
