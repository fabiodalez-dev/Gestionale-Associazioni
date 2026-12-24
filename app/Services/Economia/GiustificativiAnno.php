<?php

namespace App\Services\Economia;

use App\Http\Controllers\AllegatiController;
use App\Models\Movimento;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Pdf\PdfABlocchi;
use App\Support\CellaSicura;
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
        $movimenti = Movimento::query()
            ->with(['categoria', 'media', 'origine'])
            ->delPeriodo($dal, $al)
            ->orderBy('data')->orderBy('created_at')->orderBy('id')
            ->get();
        $movimenti->loadMorph('origine', array_fill_keys(Movimento::ORIGINI_CON_ALLEGATI, ['media']));

        $percorso = $this->temporanei->nuovaCartella().'/giustificativi.zip';
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossibile creare lo ZIP dei giustificativi.');
        }

        $righe = [['Numero', 'Data', 'Tipo', 'Categoria', 'Descrizione', 'Importo', 'File']];
        $trovati = 0;
        foreach ($movimenti->values() as $indice => $movimento) {
            $numero = $indice + 1;
            $nomi = [];
            foreach ($this->allegati($movimento, $utente) as $media) {
                $disco = Storage::disk($media->disk);
                $file = $media->getPathRelativeToRoot();
                if (! $disco->exists($file)) {
                    $nomi[] = 'file mancante: '.AllegatiController::nomeAllegato($media);

                    continue;
                }
                $nome = $this->nomeFile($movimento, $numero, count($nomi) + 1, $media);
                $zip->addFile($disco->path($file), $nome);
                // Foto e PDF sono già compressi: ricomprimerli costa solo tempo
                $zip->setCompressionName($nome, ZipArchive::CM_STORE);
                $nomi[] = $nome;
                $trovati++;
            }
            $righe[] = [
                (string) $numero, $movimento->data->format('d/m/Y'), $movimento->tipo, $movimento->categoria->nome ?? '',
                (string) $movimento->descrizione, number_format((float) $movimento->importo, 2, ',', ''), implode(' | ', $nomi),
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
     * Allegati del movimento e del documento da cui nasce.
     *
     * @return Collection<int, Media>
     */
    private function allegati(Movimento $movimento, Utente $utente): Collection
    {
        $media = $movimento->getMedia(Verbale::COLLEZIONE_ALLEGATI)->collect();
        $origine = $movimento->origineConAllegati();

        return $origine instanceof HasMedia && $utente->can('view', $origine)
            ? $media->concat($origine->getMedia(Verbale::COLLEZIONE_ALLEGATI))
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
     * @param  list<list<string>>  $righe
     */
    private function csv(array $righe): string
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
