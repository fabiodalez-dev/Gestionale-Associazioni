<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\TessereEmessePrima;
use App\Support\OraItaliana;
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
 *
 * Con l'anno sociale (issue #220) vale lo stesso, ma restano fuori anche le
 * tessere emesse prima dell'inizio del loro anno: una tessera "2026" di
 * febbraio valeva per l'anno 2025/2026 e non va portata a ottobre 2027 senza
 * che qualcuno lo scelga (TessereEmessePrima).
 */
class ProlungaTessereStagione
{
    private const TIPI = [Tessera::TIPO_SCADENZA_SOLARE, Tessera::TIPO_SCADENZA_STAGIONE, Tessera::TIPO_SCADENZA_SOCIALE];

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
     * Che cosa vuol dire un anno sociale per quote e tessere già registrate:
     * l'anno in corso, quelli dopo e quelli che cambiano rispetto a $prima.
     * Letto prima e dopo il cambio dalle configurazioni.
     *
     * @return list<array{anno: int, nome: string, periodo: string, inizio: string, quote: int, tessere: int, emesse_prima: int}>
     */
    public function riepilogo(Associazione $associazione, AnnoSociale $annoSociale, ?AnnoSociale $prima = null): array
    {
        $corrente = $annoSociale->corrente();
        $dal = min($corrente, $prima?->corrente() ?? $corrente);
        $perAnno = fn (Builder $query, string $colonna) => $query->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)->where($colonna, '>=', $dal)
            ->groupBy($colonna)->selectRaw("{$colonna} as anno_gruppo, COUNT(*) as totale")->toBase()->pluck('totale', 'anno_gruppo');
        $quote = $perAnno(Quota::query(), 'anno');
        $tessere = $perAnno(Tessera::query()->where('stato', '<>', Tessera::STATO_ANNULLATA), 'anno_validita');

        return $quote->keys()->merge($tessere->keys())->push($corrente)->map(fn ($anno): int => (int) $anno)->unique()->sort()
            ->map(fn (int $anno): array => [
                'anno' => $anno,
                'nome' => $annoSociale->nome().' '.$annoSociale->etichetta($anno),
                'periodo' => $annoSociale->periodo($anno),
                'inizio' => $annoSociale->inizio($anno)->format('d/m/Y'),
                'quote' => (int) $quote->get($anno, 0),
                'tessere' => (int) $tessere->get($anno, 0),
                'emesse_prima' => $annoSociale->sociale() ? TessereEmessePrima::query($associazione, $annoSociale, $anno)->count() : 0,
            ])->values()->all();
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
            $tipo = $annoSociale->sociale() ? Tessera::TIPO_SCADENZA_SOCIALE : Tessera::TIPO_SCADENZA_STAGIONE;

            $this->query($associazione, $annoSociale, $anno)
                ->chunkById(200, function ($tessere) use ($fine, $tipo, &$prolungate): void {
                    foreach ($tessere as $tessera) {
                        if ($this->prolungaTessera($tessera->getKey(), $fine, $tipo)) {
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
     *
     * @param  list<string>  $tipi  tipi di scadenza che si possono allungare
     */
    public function prolungaTessera(string $id, string $fine, string $tipo, array $tipi = self::TIPI): bool
    {
        return DB::transaction(function () use ($id, $fine, $tipo, $tipi): bool {
            $tessera = Tessera::query()->withoutGlobalScopes()->lockForUpdate()->find($id);

            if ($tessera === null
                || $tessera->stato === Tessera::STATO_ANNULLATA
                || ! in_array($tessera->tipo_scadenza, $tipi, true)
                || $tessera->data_scadenza->toDateString() >= $fine) {
                return false;
            }

            $valori = ['data_scadenza' => $fine, 'tipo_scadenza' => $tipo];

            if ($tessera->stato === Tessera::STATO_SCADUTA && $fine >= OraItaliana::oggi()->toDateString()) {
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
     * Tessere che il pulsante porta a fine anno.
     *
     * @return Builder<Tessera>
     */
    private function query(Associazione $associazione, AnnoSociale $annoSociale, int $anno): Builder
    {
        return $this->daAllungare($associazione, $annoSociale, $anno)
            ->when($annoSociale->sociale(), fn (Builder $q) => $q->whereDate('data_emissione', '>=', $annoSociale->inizio($anno)->toDateString()));
    }

    /**
     * Tessere dell'anno che scadono prima della sua fine.
     *
     * @return Builder<Tessera>
     */
    private function daAllungare(Associazione $associazione, AnnoSociale $annoSociale, int $anno): Builder
    {
        return Tessera::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('anno_validita', $anno)
            ->where('stato', '<>', Tessera::STATO_ANNULLATA)
            ->whereIn('tipo_scadenza', self::TIPI)
            ->whereDate('data_scadenza', '<', $annoSociale->fine($anno)->toDateString());
    }
}
