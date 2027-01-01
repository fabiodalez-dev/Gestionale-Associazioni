<?php

namespace App\Services\Soci;

use App\Exports\ModelloExport;
use App\Models\Associazione;
use App\Models\ModelloEsportazione;
use App\Models\Socio;
use App\Services\Tessere\AnnoSociale;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as FormatoExcel;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applica un modello di esportazione a un elenco già filtrato (soci, tessere o
 * tesseramenti). I filtri e il perimetro di sede sono quelli dell'elenco.
 */
class EsportaConModello
{
    private const BLOCCO = 500;

    public function __construct(private readonly CampiEsportazione $campi) {}

    /** Modello scelto nella richiesta, solo se questa persona può usarlo. */
    public function scelto(Request $request): ?ModelloEsportazione
    {
        if (! $request->filled('modello')) {
            return null;
        }
        $modello = ModelloEsportazione::query()->findOrFail($request->string('modello')->toString());
        Gate::authorize('view', $modello);

        return $modello;
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query  con un ordine stabile
     * @param  Closure(T): ?Socio  $socio  il socio della riga, con la tessera e i tesseramenti da mostrare
     * @param  string  $relazione  percorso dalla riga al socio, vuoto se la riga è il socio
     * @param  array<string, mixed>  $filtri  per il registro modifiche: nome => valore usato, di cui resta solo il nome
     */
    public function scarica(ModelloEsportazione $modello, Builder $query, Closure $socio, string $relazione = '', array $filtri = []): Response
    {
        $associazione = Associazione::query()->find($modello->associazione_id);
        $annoSociale = AnnoSociale::per($associazione);
        $vuoti = $this->campi->senzaDato($modello, $associazione);
        $precarica = [];
        foreach ($this->campi->relazioni($modello, $annoSociale) as $chiave => $valore) {
            $precarica = is_int($chiave) ? [...$precarica, $relazione.$valore] : [...$precarica, $relazione.$chiave => $valore];
        }
        // Scope di associazione e di sede fissati ora, non quando parte lo stream
        $query = $query->with($precarica)
            ->where($query->qualifyColumn('associazione_id'), $modello->associazione_id)
            ->applyScopes();

        activity('accessi')->causedBy(auth()->user())->performedOn($modello)->event('esportato')
            ->withProperties(['associazione_id' => $modello->associazione_id, 'righe' => (clone $query)->toBase()->getCountForPagination(), 'filtri' => array_keys(array_filter($filtri))])
            ->log("Soci esportati con il modello «{$modello->nome}»");

        $righe = fn (): Generator => $this->righe($modello, $query, $socio, $annoSociale, $vuoti);
        $nome = (Str::slug($modello->nome) ?: 'esportazione').'-'.OraItaliana::adesso()->format('Ymd-His').'.'.$modello->formato;

        if ($modello->formato === 'xlsx') {
            return Excel::download(new ModelloExport($righe), $nome, FormatoExcel::XLSX);
        }

        return response()->streamDownload(function () use ($righe, $modello): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($righe() as $riga) {
                fwrite($out, self::rigaCsv($riga, $modello->separatore));
            }
            fclose($out);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Excel italiano divide sul punto e virgola qualunque sia il separatore del
     * file, e a metà riga non riconosce le virgolette: con gli altri separatori
     * nei valori non restano né punti e virgola né a capo, così un pezzo di
     * testo non può diventare una cella nuova.
     *
     * @param  array<int, mixed>  $riga
     */
    private static function rigaCsv(array $riga, string $separatore): string
    {
        $celle = array_map(function (mixed $v) use ($separatore): string {
            $testo = is_float($v) ? number_format($v, 2, ',', '') : (string) $v;
            if ($separatore !== ';') {
                $testo = str_replace(["\r\n", "\r", "\n", ';'], [' ', ' ', ' ', ','], $testo);
            }

            return '"'.str_replace('"', '""', $testo).'"';
        }, $riga);

        return implode($separatore === 'tab' ? "\t" : $separatore, $celle)."\n";
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  Closure(T): ?Socio  $socio
     * @param  array<string, string>  $vuoti
     * @return Generator<int, array<int, mixed>>
     */
    private function righe(ModelloEsportazione $modello, Builder $query, Closure $socio, AnnoSociale $annoSociale, array $vuoti): Generator
    {
        if ($modello->con_intestazioni) {
            yield CellaSicura::riga(array_column($modello->colonne, 'intestazione'));
        }
        foreach ($query->lazy(self::BLOCCO) as $elemento) {
            $persona = $socio($elemento);
            if ($persona === null) {
                continue;
            }
            yield CellaSicura::riga(array_map(
                fn (array $c): string|float|null => match (true) {
                    $c['campo'] === CampiEsportazione::FISSO => (string) $c['valore'],
                    isset($vuoti[$c['campo']]) => null,
                    default => $this->campi->valore($persona, $c['campo'], $modello->formato_data, $annoSociale),
                },
                $modello->colonne,
            ));
        }
    }
}
