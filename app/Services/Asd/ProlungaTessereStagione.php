<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;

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
                        $tessera->update([
                            'data_scadenza' => $fine,
                            'tipo_scadenza' => Tessera::TIPO_SCADENZA_STAGIONE,
                        ]);
                        $prolungate++;
                    }
                });
        }

        return $prolungate;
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
