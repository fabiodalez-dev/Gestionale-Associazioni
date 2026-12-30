<?php

namespace App\Services\Economia;

use App\Http\Controllers\AllegatiController;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Pdf\PdfABlocchi;
use App\Support\CellaSicura;
use Generator;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use ZipArchive;

/**
 * ZIP dei giustificativi di un esercizio di prima nota, con i file rinominati per
 * data e numero del movimento e un elenco CSV. Comprende gli allegati della
 * fattura o del rimborso da cui nasce il movimento, se chi scarica può vederli.
 */
class GiustificativiAnno
{
    public function __construct(private readonly PdfABlocchi $temporanei) {}

    /**
     * Percorso dello ZIP (temporaneo: lo cancella la risposta, o la pulizia
     * schedulata se la risposta si interrompe). Null se non c'è nessun file.
     */
    public function zip(string $dal, string $al, Utente $utente): ?string
    {
        $percorso = $this->temporanei->nuovaCartella().'/giustificativi.zip';
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossibile creare lo ZIP dei giustificativi.');
        }

        $righe = [['Numero', 'Data', 'Tipo', 'Categoria', 'Descrizione', 'Importo', 'File']];
        $trovati = 0;
        foreach ($this->movimenti($dal, $al, $utente) as $numero => ['movimento' => $movimento, 'file' => $file]) {
            foreach ($file as $uno) {
                if ($uno['percorso'] === null) {
                    continue;
                }
                $zip->addFile(Storage::disk($uno['disco'])->path($uno['percorso']), $uno['nome']);
                // Foto e PDF sono già compressi: ricomprimerli costa solo tempo
                $zip->setCompressionName($uno['nome'], ZipArchive::CM_STORE);
                $trovati++;
            }
            $righe[] = [
                (string) $numero, $movimento->data->format('d/m/Y'), $movimento->tipo, $movimento->categoria->nome ?? '',
                (string) $movimento->descrizione, number_format((float) $movimento->importo, 2, ',', ''), implode(' | ', array_column($file, 'nome')),
            ];
        }

        $zip->addFromString('elenco.csv', $this->csv($righe));
        $chiuso = $zip->close();
        if ($trovati === 0) {
            @unlink($percorso);

            return null;
        }
        if (! $chiuso) {
            throw new RuntimeException('Impossibile completare lo ZIP dei giustificativi.');
        }

        return $percorso;
    }

    /**
     * I movimenti del periodo numerati da 1, ognuno con i suoi file: percorso
     * nullo se il file non c'è più. Un blocco alla volta, per non tenerli
     * tutti in memoria.
     *
     * @return Generator<int, array{movimento: Movimento, file: list<array{nome: string, disco: string, percorso: string|null}>}>
     */
    public function movimenti(string $dal, string $al, Utente $utente): Generator
    {
        $movimenti = Movimento::query()
            ->with(['categoria', 'conto', 'media', 'origine' => fn (MorphTo $origine) => $origine->morphWith(array_fill_keys(Movimento::ORIGINI_CON_ALLEGATI, ['media']))])
            ->delPeriodo($dal, $al)
            ->orderBy('data')->orderBy('created_at')->orderBy('id')
            ->lazy(500);

        $numero = 0;
        foreach ($movimenti as $movimento) {
            $numero++;
            $file = [];
            foreach ($this->allegati($movimento, $utente) as $media) {
                $percorso = $media->getPathRelativeToRoot();
                $esiste = Storage::disk($media->disk)->exists($percorso);
                $file[] = [
                    'nome' => $esiste ? $this->nomeFile($movimento, $numero, count($file) + 1, $media) : 'file mancante: '.AllegatiController::nomeAllegato($media),
                    'disco' => $media->disk,
                    'percorso' => $esiste ? $percorso : null,
                ];
            }
            yield $numero => ['movimento' => $movimento, 'file' => $file];
        }
    }

    /**
     * Allegati del movimento e del documento da cui nasce, con la nota spese dei rimborsi.
     *
     * @return Collection<int, Media>
     */
    public function allegati(Movimento $movimento, Utente $utente): Collection
    {
        $media = $movimento->getMedia(Verbale::COLLEZIONE_ALLEGATI)->collect();
        $origine = $movimento->origineConAllegati();

        return $origine instanceof HasMedia && $utente->can('view', $origine)
            ? $media->concat($origine->getMedia(Verbale::COLLEZIONE_ALLEGATI))
                ->concat($origine instanceof RimborsoSpese ? $origine->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA) : [])
            : $media;
    }

    private function nomeFile(Movimento $movimento, int $numero, int $parte, Media $media): string
    {
        $estensione = strtolower(pathinfo((string) $media->file_name, PATHINFO_EXTENSION));

        return sprintf('%s_%04d-%d_%s%s', $movimento->data->format('Y-m-d'), $numero, $parte,
            Str::limit(Str::slug((string) $movimento->descrizione), 60, '') ?: $movimento->tipo,
            $estensione !== '' ? '.'.$estensione : '');
    }

    /**
     * CSV con intestazione BOM, per Excel, e celle protette.
     *
     * @param  list<list<string>>  $righe
     */
    public function csv(array $righe): string
    {
        $file = fopen('php://temp', 'r+');
        fwrite($file, "\xEF\xBB\xBF");
        foreach ($righe as $riga) {
            fputcsv($file, CellaSicura::riga($riga), ';', '"', '');
        }
        rewind($file);
        $testo = (string) stream_get_contents($file);
        fclose($file);

        return $testo;
    }
}
