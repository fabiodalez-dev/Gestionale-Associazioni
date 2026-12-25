<?php

namespace App\Services\Struttura;

use App\Models\Associazione;
use App\Services\Esportazione\MappaDati;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

/**
 * File caricati da un'associazione che si elimina: foto, documenti, allegati.
 * Le righe del database spariscono a cascata senza avvisare la libreria dei
 * file, che altrimenti lascerebbe tutto sul disco.
 */
class FileAssociazione
{
    /** Cartelle del disco privato che non contengono documenti di una sola associazione. */
    private const RISERVATE = ['aggiornamenti', 'esportazioni', 'importa-associazione', 'personal-data-exports'];

    public function __construct(private readonly MappaDati $mappa) {}

    /**
     * Da chiamare nella transazione, prima di cancellare l'associazione: i file
     * si riconoscono dalle sue righe. Dal disco si tolgono dopo il commit.
     */
    public function elimina(Associazione $associazione): void
    {
        $cartelle = $documenti = $conFile = [];
        foreach (Media::query()->whereIn('id', $this->mappa->media($associazione->id, [])->select('id'))->lazyById(500) as $media) {
            $cartella = rtrim(PathGeneratorFactory::create($media)->getPath($media), '/');
            // Ogni file ha la cartella col suo numero: un percorso diverso potrebbe essere in comune
            if (basename($cartella) === (string) $media->id) {
                foreach (array_unique(array_filter([$media->disk, $media->conversions_disk])) as $disco) {
                    $cartelle[] = [$disco, $cartella];
                }
            }
            $conFile[$media->getPathRelativeToRoot()] = true;
        }
        // Documenti di prima della libreria dei file
        foreach (['documenti', 'documenti_socio'] as $tabella) {
            foreach ($this->mappa->query($tabella, $associazione->id)->where('percorso_file', '!=', '')->pluck('percorso_file') as $percorso) {
                if (! isset($conFile[$percorso]) && $this->documento((string) $percorso)) {
                    $documenti[] = (string) $percorso;
                }
            }
        }
        foreach (array_chunk(array_keys($this->mappa->media($associazione->id, [])->pluck('id', 'id')->all()), 500) as $id) {
            DB::table('media')->whereIn('id', $id)->delete();
        }

        DB::afterCommit(function () use ($cartelle, $documenti): void {
            foreach ($cartelle as [$disco, $cartella]) {
                rescue(fn () => Storage::disk($disco)->deleteDirectory($cartella));
            }
            foreach (array_unique($documenti) as $percorso) {
                // Le righe di questa associazione non ci sono più: se il file è ancora citato è anche di altri
                if (! DB::table('documenti')->where('percorso_file', $percorso)->exists() && ! DB::table('documenti_socio')->where('percorso_file', $percorso)->exists()) {
                    rescue(fn () => Storage::disk('local')->delete($percorso));
                }
            }
        });
    }

    /** Un file dentro una cartella di documenti del disco privato, senza risalire altrove. */
    private function documento(string $percorso): bool
    {
        return preg_match('#^[^/\\\\]+/#', $percorso) === 1
            && ! str_contains($percorso, '..')
            && ! in_array(strtok($percorso, '/'), [...self::RISERVATE, (string) config('backup.backup.name')], true);
    }
}
