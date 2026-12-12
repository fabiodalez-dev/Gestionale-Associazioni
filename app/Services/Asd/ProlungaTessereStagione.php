<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Passaggio al tesseramento a stagione a metà anno (issue #83, fase 2).
 *
 * Con la stagione l'anno della tessera diventa l'anno in cui comincia la
 * stagione: le tessere "2026" emesse a calendario solare valgono ora per
 * la stagione 2026/27 ma scadono ancora il 31/12/2026, e da gennaio ad
 * agosto il socio risulterebbe senza tessera valida. Lo stesso succede
 * spostando il mese di inizio della stagione.
 *
 * daProlungare() conta le tessere dell'anno sociale in corso e dei
 * successivi che scadono prima della fine della loro stagione; prolunga()
 * le porta a fine stagione (tipo scadenza "stagione"), con un salvataggio
 * per tessera così il registro modifiche le traccia (tutte le sedi:
 * è un'impostazione dell'associazione). Restano fuori le
 * tessere annullate e quelle a scadenza annuale (365 giorni dall'emissione),
 * che hanno una scadenza propria.
 */
class ProlungaTessereStagione
{
    /**
     * Letta dall'avviso nelle configurazioni (_avviso-stagione).
     *
     * @api
     *
     * @return array{totale: int, per_anno: array<int, int>}|null null se il tesseramento non è a stagione
     */
    public function daProlungare(Associazione $associazione): ?array
    {
        $annoSociale = AnnoSociale::per($associazione);

        if (! $annoSociale->stagionale()) {
            return null;
        }

        $perAnno = [];
        foreach ($this->anni($associazione, $annoSociale) as $anno) {
            $conteggio = $this->query($associazione, $annoSociale, $anno)->count();
            if ($conteggio > 0) {
                $perAnno[$anno] = $conteggio;
            }
        }

        return ['totale' => array_sum($perAnno), 'per_anno' => $perAnno];
    }

    /**
     * @return int tessere prolungate
     */
    public function prolunga(Associazione $associazione): int
    {
        $annoSociale = AnnoSociale::per($associazione);

        if (! $annoSociale->stagionale()) {
            return 0;
        }

        $prolungate = 0;
        foreach ($this->anni($associazione, $annoSociale) as $anno) {
            $fine = $annoSociale->fine($anno)->toDateString();

            $this->query($associazione, $annoSociale, $anno)
                ->chunkById(200, function ($tessere) use ($fine, &$prolungate): void {
                    foreach ($tessere as $tessera) {
                        if ($this->prolungaTessera($tessera->getKey(), $fine)) {
                            $prolungate++;
                        }
                    }
                });
        }

        return $prolungate;
    }

    /**
     * Rilegge la tessera sotto lock prima di scriverla: una scadenza
     * allungata a mano dopo la lettura del blocco non va accorciata. Una
     * tessera "Scaduta" che torna nel periodo di validità torna "Attiva";
     * sospese e altri stati restano come sono.
     */
    private function prolungaTessera(string $id, string $fine): bool
    {
        return DB::transaction(function () use ($id, $fine): bool {
            $tessera = Tessera::query()->withoutGlobalScopes()->lockForUpdate()->find($id);

            if ($tessera === null
                || $tessera->stato === Tessera::STATO_ANNULLATA
                || ! in_array($tessera->tipo_scadenza, [Tessera::TIPO_SCADENZA_SOLARE, Tessera::TIPO_SCADENZA_STAGIONE], true)
                || $tessera->data_scadenza->toDateString() >= $fine) {
                return false;
            }

            $valori = ['data_scadenza' => $fine, 'tipo_scadenza' => Tessera::TIPO_SCADENZA_STAGIONE];

            if ($tessera->stato === Tessera::STATO_SCADUTA && $fine >= today()->toDateString()) {
                $valori['stato'] = Tessera::STATO_ATTIVA;
            }

            $tessera->update($valori);

            return true;
        });
    }

    /**
     * Anni con tessere da controllare: l'anno sociale in corso e i
     * successivi (rinnovi anticipati).
     *
     * @return list<int>
     */
    private function anni(Associazione $associazione, AnnoSociale $annoSociale): array
    {
        return Tessera::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('anno_validita', '>=', $annoSociale->corrente())
            ->distinct()
            ->orderBy('anno_validita')
            ->pluck('anno_validita')
            ->map(fn ($anno): int => (int) $anno)
            ->all();
    }

    /**
     * @return Builder<Tessera>
     */
    private function query(Associazione $associazione, AnnoSociale $annoSociale, int $anno): Builder
    {
        return Tessera::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('anno_validita', $anno)
            ->where('stato', '<>', Tessera::STATO_ANNULLATA)
            ->whereIn('tipo_scadenza', [Tessera::TIPO_SCADENZA_SOLARE, Tessera::TIPO_SCADENZA_STAGIONE])
            ->whereDate('data_scadenza', '<', $annoSociale->fine($anno)->toDateString());
    }
}
