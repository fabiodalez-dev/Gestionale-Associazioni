<?php

namespace App\Services\Adempimenti;

use App\Http\Controllers\AllegatiController;
use App\Models\Bando;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\SpesaBando;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Economia\GiustificativiAnno;
use App\Services\Pdf\PdfABlocchi;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use ZipArchive;

/**
 * Quello che chiede un ente per il rendiconto di un bando, in uno ZIP: il
 * prospetto, l'elenco delle spese e le pezze giustificative. Il numero di una
 * spesa è lo stesso nel PDF, nell'elenco e nel nome dei file (#383).
 */
class FascicoloBando
{
    public function __construct(private readonly GiustificativiAnno $giustificativi, private readonly PdfABlocchi $temporanei) {}

    /**
     * Le spese nell'ordine del prospetto, numerate da 1.
     *
     * @return Collection<int, SpesaBando>
     */
    public function spese(Bando $bando): Collection
    {
        return $bando->spese()->with(['movimento.media', 'movimento.origine' => fn (MorphTo $o) => $o->morphWith(array_fill_keys(Movimento::ORIGINI_CON_ALLEGATI, ['media']))])->get()->toBase()
            ->sortBy(fn (SpesaBando $s): array => [$s->voce, (string) $s->movimento?->data->toDateString(), (string) $s->created_at, $s->id])
            ->values()->keyBy(fn (SpesaBando $s, int $i): int => $i + 1);
    }

    /**
     * Spese rendicontate senza nessun file che le provi: da completare prima
     * di chiudere il rendiconto.
     *
     * @return Collection<int, Movimento>
     */
    public function senzaGiustificativo(Bando $bando): Collection
    {
        return Movimento::query()->whereIn('id', $bando->spese()->select('movimento_id'))->senzaGiustificativo()->orderBy('data')->orderBy('created_at')->get()->toBase();
    }

    /** Percorso dello ZIP, che la risposta cancella. C'è anche senza allegati: prospetto ed elenco bastano a vedere che cosa manca. */
    public function zip(Bando $bando, Utente $utente, string $prospetto): string
    {
        $percorso = $this->temporanei->nuovaCartella().'/fascicolo.zip';
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossibile creare lo ZIP del bando.');
        }
        $zip->addFromString('rendiconto-bando.pdf', $prospetto);

        $euro = fn (string|float|null $v): string => number_format((float) $v, 2, ',', '');
        $righe = [['N.', 'Voce', 'Data', 'Fornitore', 'Descrizione', 'Importo del movimento', 'IVA detraibile', 'Importo rendicontato', 'File', 'Da controllare']];
        /** @var array<string, array{list<string>, string}> $fatti movimenti già messi: divisi fra più voci, i file ci sono una volta sola */
        $fatti = [];
        foreach ($this->spese($bando) as $numero => $spesa) {
            $movimento = $spesa->movimento;
            if ($movimento === null) {
                $righe[] = [(string) $numero, $spesa->voce, '', '', '', '', '', $euro($spesa->importo), '', 'non è più in prima nota'];

                continue;
            }
            [$file, $avviso] = $fatti[$movimento->id] ??= $this->allega($zip, $movimento, $numero, $utente);
            $origine = $movimento->origine;
            $righe[] = [
                (string) $numero, $spesa->voce, $movimento->data->format('d/m/Y'),
                $origine instanceof FatturaRicevuta && $utente->can('view', $origine) ? (string) $origine->fornitore : '',
                (string) $movimento->descrizione, $euro($movimento->importo), $euro($movimento->imposta_detraibile), $euro($spesa->importo),
                implode(' | ', $file), $avviso,
            ];
        }
        $zip->addFromString('spese-rendicontate.csv', $this->giustificativi->csv($righe));
        if (! $zip->close()) {
            throw new RuntimeException('Impossibile completare lo ZIP del bando.');
        }

        return $percorso;
    }

    /**
     * Mette nello ZIP i file di un movimento. L'avviso dice perché manca la
     * prova: nessun file, un file perso, o un allegato che chi esporta non vede.
     *
     * @return array{list<string>, string}
     */
    private function allega(ZipArchive $zip, Movimento $movimento, int $numero, Utente $utente): array
    {
        [$file, $avvisi, $prove] = [[], [], 0];
        foreach ($this->giustificativi->allegati($movimento, $utente) as $media) {
            // La nota spese la fa il gestionale: accompagna le ricevute, non le sostituisce
            $prove += (int) ($media->collection_name !== RimborsoSpese::COLLEZIONE_DISTINTA);
            $disco = Storage::disk($media->disk);
            if (! $disco->exists($media->getPathRelativeToRoot())) {
                $avvisi[] = 'file non più presente: '.AllegatiController::nomeAllegato($media);

                continue;
            }
            $nome = $this->nomeFile($movimento, $numero, count($file) + 1, $media);
            $zip->addFile($disco->path($media->getPathRelativeToRoot()), 'giustificativi/'.$nome);
            $zip->setCompressionName('giustificativi/'.$nome, ZipArchive::CM_STORE);
            $file[] = $nome;
        }
        $origine = $movimento->origineConAllegati();
        if ($origine instanceof HasMedia && ! $utente->can('view', $origine) && $origine->getMedia(Verbale::COLLEZIONE_ALLEGATI)->isNotEmpty()) {
            $avvisi[] = 'altri allegati che chi ha preparato il fascicolo non può vedere';
        } elseif ($prove === 0) {
            $avvisi[] = 'nessun giustificativo';
        }

        return [$file, implode('; ', $avvisi)];
    }

    private function nomeFile(Movimento $movimento, int $numero, int $parte, Media $media): string
    {
        $estensione = strtolower(pathinfo((string) $media->file_name, PATHINFO_EXTENSION));

        return sprintf('%03d-%d_%s_%s%s', $numero, $parte, $movimento->data->format('Y-m-d'),
            Str::limit(Str::slug((string) $movimento->descrizione), 60, '') ?: 'spesa', $estensione !== '' ? '.'.$estensione : '');
    }
}
