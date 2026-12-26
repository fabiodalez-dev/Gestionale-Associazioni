<?php

namespace App\Services\Relazioni;

use App\Models\Cessazione;
use App\Models\Donazione;
use App\Models\EventoPartecipante;
use App\Models\Movimento;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TurnoAssegnazione;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Anno in cifre" (f.25 del piano "Organizzazione 3"): aggrega le metriche
 * annuali del tenant e le confronta con l'anno precedente per la pagina
 * Statistiche annuali (grafici Chart.js) e l'export PDF per l'assemblea.
 *
 * Tutte le query si appoggiano al global scope BelongsToAssociazione
 * (isolamento multi-tenant). L'anno è l'esercizio (CalendarioEsercizi), di
 * norma l'anno solare; le tessere sono quelle dell'anno sociale in corso alla fine.
 *
 * @phpstan-type Metriche array{
 *     nuovi_soci: int, cessazioni: int, retention: float, tessere: int,
 *     partecipazioni: int, ore_volontariato: float, entrate: float,
 *     uscite: float, saldo: float, donazioni: float
 * }
 */
class StatisticheAnnualiService
{
    /**
     * Metriche dei due anni a confronto + variazioni percentuali.
     *
     * @return array{
     *     anno: int,
     *     anno_precedente: int,
     *     etichetta: string,
     *     etichetta_precedente: string,
     *     periodo: string,
     *     corrente: Metriche,
     *     precedente: Metriche,
     *     variazioni: array<string, ?float>
     * }
     */
    public function confronto(int $anno): array
    {
        $calendario = CalendarioEsercizi::delTenant();
        $corrente = $this->metriche($anno);
        $precedente = $this->metriche($anno - 1);

        $variazioni = [];
        foreach ($corrente as $chiave => $valore) {
            $variazioni[$chiave] = $this->variazionePercentuale(
                (float) $precedente[$chiave],
                (float) $valore
            );
        }

        return [
            'anno' => $anno,
            'anno_precedente' => $anno - 1,
            'etichetta' => $calendario->etichetta($anno),
            'etichetta_precedente' => $calendario->etichetta($anno - 1),
            'periodo' => $calendario->periodo($anno),
            'corrente' => $corrente,
            'precedente' => $precedente,
            'variazioni' => $variazioni,
        ];
    }

    /**
     * Tutte le metriche di un esercizio.
     *
     * @return Metriche
     */
    public function metriche(int $anno): array
    {
        $calendario = CalendarioEsercizi::delTenant();
        [$dal, $al] = $calendario->giorni($anno);
        $nelPeriodo = fn (string $campo): \Closure => fn (Builder $q) => $q->whereDate($campo, '>=', $dal)->whereDate($campo, '<=', $al);

        $nuoviSoci = Socio::query()->where('stato', '!=', Socio::STATO_NON_AMMESSO)->tap($nelPeriodo('data_iscrizione'))->count();
        $cessazioni = Cessazione::query()->tap($nelPeriodo('data'))->count();

        // Soci attivi a fine anno precedente (base di calcolo della retention)
        $baseInizio = Socio::query()->where('stato', '!=', Socio::STATO_NON_AMMESSO)
            ->whereDate('data_iscrizione', '<', $dal)
            ->count();

        $retention = $baseInizio > 0
            ? round((($baseInizio - $cessazioni) / $baseInizio) * 100, 1)
            : 0.0;

        $tessere = Tessera::query()->where('anno_validita', AnnoSociale::delTenant()->corrente($calendario->al($anno)))->count();

        $partecipazioni = EventoPartecipante::query()
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->whereHas('evento', $nelPeriodo('data_evento'))
            ->whereDoesntHave('evento', fn ($q) => $q->whereNotNull('annullato_at'))
            ->count();

        $oreVolontariato = round((float) TurnoAssegnazione::query()
            ->whereNotNull('ore_effettive')
            ->whereHas('turno', $nelPeriodo('data'))
            ->sum('ore_effettive'), 2);

        $entrate = round((float) Movimento::query()
            ->where('tipo', Movimento::TIPO_ENTRATA)
            ->tap($nelPeriodo('data'))
            ->sum('importo'), 2);

        $uscite = round((float) Movimento::query()
            ->where('tipo', Movimento::TIPO_USCITA)
            ->tap($nelPeriodo('data'))
            ->sum('importo'), 2);

        $donazioni = round((float) Donazione::query()
            ->where('stato', Donazione::STATO_PAGATA)
            ->tap($nelPeriodo('pagata_at'))
            // Rimborsata nello stesso esercizio: come nel riepilogo dei donatori, non conta
            ->where(fn ($q) => $q->whereNull('rimborsata_il')->orWhereDate('rimborsata_il', '>', $al))
            ->sum('importo'), 2);

        return [
            'nuovi_soci' => $nuoviSoci,
            'cessazioni' => $cessazioni,
            'retention' => $retention,
            'tessere' => $tessere,
            'partecipazioni' => $partecipazioni,
            'ore_volontariato' => $oreVolontariato,
            'entrate' => $entrate,
            'uscite' => $uscite,
            'saldo' => round($entrate - $uscite, 2),
            'donazioni' => $donazioni,
        ];
    }

    /**
     * Variazione percentuale fra due valori (null se la base è zero:
     * "nuovo" senza confronto significativo).
     */
    private function variazionePercentuale(float $base, float $valore): ?float
    {
        if (abs($base) < 0.0001) {
            return null;
        }

        return round((($valore - $base) / abs($base)) * 100, 1);
    }

    /**
     * Anni per cui esistono dati (per il selettore della pagina).
     * Include sempre l'anno corrente.
     *
     * @return list<int>
     */
    public function anniDisponibili(): array
    {
        $anni = [];
        $calendario = CalendarioEsercizi::delTenant();

        foreach (Socio::query()->pluck('data_iscrizione') as $data) {
            if ($data !== null) {
                $anni[$calendario->corrente($data)] = true;
            }
        }

        $anni[$calendario->corrente()] = true;

        $lista = array_keys($anni);
        rsort($lista);

        return $lista;
    }
}
