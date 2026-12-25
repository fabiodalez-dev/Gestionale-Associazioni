<?php

namespace App\Services\VolontariTurni;

use App\Models\Associazione;
use App\Models\Mansione;
use App\Models\Progetto;
use App\Models\Sede;
use App\Models\TurnoAssegnazione;
use App\Settings\EnteSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Valore delle ore di volontariato (costi figurativi): ore prestate per la
 * tariffa scritta dall'associazione. Contano solo le ore di chi era iscritto
 * nel registro dei volontari quel giorno (art. 3, comma 3, lettera a, DM
 * 107/2021). La tariffa è fissata sulle ore quando si registrano.
 */
class ValoreVolontariato
{
    /** Tariffa di oggi per una mansione, o quella dell'associazione. */
    public function tariffa(string $associazioneId, ?string $mansioneId): ?string
    {
        $dellaMansione = $mansioneId === null ? null : Mansione::query()->forAssociazione($associazioneId)->whereKey($mansioneId)->value('valore_orario');

        return $dellaMansione ?? Associazione::query()->find($associazioneId)?->impostazioni(EnteSettings::class)->valore_ora_volontario;
    }

    /**
     * Ore e valore del periodo. 'senza_tariffa' sono ore di iscritti nel
     * registro ancora senza valore, 'fuori_registro' le ore che non contano.
     *
     * @return array{ore: float, valore: float, senza_tariffa: float, fuori_registro: float}
     */
    public function totali(string $dal, string $al, ?string $progettoId = null): array
    {
        return $this->somma($this->righe($dal, $al, $progettoId));
    }

    /**
     * Totali e dettaglio per mansione, progetto e sede del volontario.
     *
     * @return array{totali: array{ore: float, valore: float, senza_tariffa: float, fuori_registro: float}, gruppi: array<string, list<array{nome: string, ore: float, valore: float, senza_tariffa: float}>>}
     */
    public function riepilogo(string $dal, string $al): array
    {
        $righe = $this->righe($dal, $al);
        $gruppi = [];
        foreach (['Mansione' => ['mansione_id', Mansione::class], 'Progetto' => ['progetto_id', Progetto::class], 'Sede' => ['sede_id', Sede::class]] as $titolo => [$campo, $modello]) {
            $nomi = $modello::query()->whereIn('id', $righe->pluck($campo)->filter()->unique())->pluck('nome', 'id');
            $gruppi[$titolo] = $righe->where('nel_registro', 1)
                ->groupBy(fn (stdClass $r) => (string) ($nomi[$r->{$campo}] ?? 'Senza '.strtolower($titolo)))
                ->map(fn (Collection $g, string $nome) => ['nome' => $nome] + array_diff_key($this->somma($g), ['fuori_registro' => 0]))
                ->sortByDesc('ore')->values()->all();
        }

        return ['totali' => $this->somma($righe), 'gruppi' => $gruppi];
    }

    /**
     * Assegna la tariffa di oggi alle ore del periodo che non ne hanno una.
     * Le ore che hanno già un valore non cambiano.
     */
    public function completa(string $associazioneId, string $dal, string $al): int
    {
        $ore = fn (): Builder => TurnoAssegnazione::query()->whereNotNull('ore_effettive')->whereNull('turni_assegnazioni.valore_orario')
            ->whereHas('turno', fn (Builder $q) => $q->withoutGlobalScope('sede')->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al));

        $aggiornate = 0;
        foreach (Mansione::query()->pluck('id')->push(null) as $mansioneId) {
            $tariffa = $this->tariffa($associazioneId, $mansioneId);
            if ($tariffa !== null) {
                $aggiornate += $ore()->whereHas('turno', fn (Builder $q) => $q->withoutGlobalScope('sede')->where('mansione_id', $mansioneId))->update(['valore_orario' => $tariffa]);
            }
        }

        return $aggiornate;
    }

    /** @return Collection<int, stdClass> */
    private function righe(string $dal, string $al, ?string $progettoId = null): Collection
    {
        // Compreso il giorno in cui l'attività finisce: un volontario occasionale può averne uno solo
        $registro = DB::table('registro_volontari')->selectRaw('1')
            ->whereColumn('registro_volontari.associazione_id', 'turni_assegnazioni.associazione_id')
            // Chi è scritto nel registro senza numero socio si riconosce dal codice fiscale
            ->where(fn ($q) => $q->whereColumn('registro_volontari.socio_id', 'turni_assegnazioni.socio_id')
                ->orWhere(fn ($cf) => $cf->whereNull('registro_volontari.socio_id')->whereColumn('registro_volontari.codice_fiscale', 'soci.codice_fiscale')))
            ->whereColumn('registro_volontari.iniziato_il', '<=', 'turni.data')
            ->where(fn ($q) => $q->whereNull('registro_volontari.cessato_il')->orWhereColumn('registro_volontari.cessato_il', '>=', 'turni.data'));

        // Prima una riga per presenza, poi le somme: raggruppare per il risultato di EXISTS non va su tutti i motori
        $presenze = TurnoAssegnazione::query()
            ->join('turni', 'turni.id', '=', 'turni_assegnazioni.turno_id')
            ->join('soci', 'soci.id', '=', 'turni_assegnazioni.socio_id')
            ->whereNotNull('turni_assegnazioni.ore_effettive')
            ->whereDate('turni.data', '>=', $dal)
            ->whereDate('turni.data', '<=', $al)
            ->when($progettoId !== null, fn (Builder $q) => $q->where('turni.progetto_id', $progettoId))
            ->select(['turni.mansione_id', 'turni.progetto_id', 'soci.sede_id', 'turni_assegnazioni.ore_effettive', 'turni_assegnazioni.valore_orario'])
            ->selectRaw('CASE WHEN EXISTS ('.$registro->toSql().') THEN 1 ELSE 0 END AS nel_registro');

        return DB::query()->fromSub($presenze->toBase(), 'presenze')
            ->select(['mansione_id', 'progetto_id', 'sede_id', 'nel_registro'])
            ->selectRaw('SUM(ore_effettive) AS ore')
            ->selectRaw('SUM(ROUND(ore_effettive * valore_orario, 2)) AS valore')
            ->selectRaw('SUM(CASE WHEN valore_orario IS NULL THEN ore_effettive ELSE 0 END) AS senza_tariffa')
            ->groupBy('mansione_id', 'progetto_id', 'sede_id', 'nel_registro')
            ->get();
    }

    /**
     * @param  Collection<int, stdClass>  $righe
     * @return array{ore: float, valore: float, senza_tariffa: float, fuori_registro: float}
     */
    private function somma(Collection $righe): array
    {
        $iscritti = $righe->where('nel_registro', 1);

        return [
            'ore' => round((float) $iscritti->sum('ore'), 2),
            'valore' => round((float) $iscritti->sum('valore'), 2),
            'senza_tariffa' => round((float) $iscritti->sum('senza_tariffa'), 2),
            'fuori_registro' => round((float) $righe->where('nel_registro', 0)->sum('ore'), 2),
        ];
    }
}
