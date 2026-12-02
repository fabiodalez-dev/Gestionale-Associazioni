<?php

namespace App\Services\Integrita\Regole;

use App\Models\Associazione;
use App\Services\Integrita\RegolaIntegritaConVerifica;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Allegati (media library) il cui file non c'è più sul disco: il download
 * dà errore. L'associazione si ricava dal modello a cui è legato il file
 * (l'associazione stessa per il logo, la colonna associazione_id per gli
 * altri). Non riparabile in automatico: il file va ricaricato oppure
 * l'allegato eliminato da chi lo gestisce.
 */
class FileAllegatiMancanti implements RegolaIntegritaConVerifica
{
    public function codice(): string
    {
        return 'file-allegati-mancanti';
    }

    public function titolo(): string
    {
        return 'Allegati senza file su disco';
    }

    public function query(?string $associazioneId): Builder
    {
        $parti = [];

        foreach (DB::table('media')->distinct()->pluck('model_type') as $tipo) {
            $classe = Relation::getMorphedModel((string) $tipo) ?? (string) $tipo;

            if (! class_exists($classe) || ! is_subclass_of($classe, Model::class)) {
                continue;
            }

            $modello = new $classe;
            $base = DB::table('media')->where('media.model_type', $tipo);

            if ($modello instanceof Associazione) {
                $parte = $base->select('media.*', 'media.model_id as associazione_id');
                $parte->when($associazioneId !== null, fn ($q) => $q->where('media.model_id', $associazioneId));
            } elseif (Schema::hasColumn($modello->getTable(), 'associazione_id')) {
                $tabella = $modello->getTable();
                $parte = $base->join($tabella, "{$tabella}.{$modello->getKeyName()}", '=', 'media.model_id')
                    ->select('media.*', "{$tabella}.associazione_id");
                $parte->when($associazioneId !== null, fn ($q) => $q->where("{$tabella}.associazione_id", $associazioneId));
            } else {
                // Senza associazione (es. file di piattaforma): solo dalla console
                if ($associazioneId !== null) {
                    continue;
                }
                $parte = $base->select('media.*', DB::raw('NULL as associazione_id'));
            }

            $parti[] = $parte;
        }

        if ($parti === []) {
            return DB::table('media')->whereRaw('1 = 0')->select('media.*', DB::raw('NULL as associazione_id'));
        }

        $query = array_shift($parti);
        foreach ($parti as $parte) {
            $query->unionAll($parte);
        }

        return DB::query()->fromSub($query, 'allegati')->orderBy('id');
    }

    public function verifica(object $riga): bool
    {
        try {
            $media = $this->media($riga);

            return ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot());
        } catch (Throwable) {
            // Disco non più configurato o percorso non calcolabile: il file
            // non è raggiungibile, come se mancasse
            return true;
        }
    }

    public function descrivi(object $riga): string
    {
        $modello = class_basename((string) $riga->model_type);

        return sprintf('File «%s» (%s, %s): manca sul disco «%s»', (string) $riga->file_name, $modello, (string) $riga->collection_name, (string) $riga->disk);
    }

    public function riparabile(): bool
    {
        return false;
    }

    public function ripara(string $associazioneId): int
    {
        return 0;
    }

    public function istruzioniManuali(): string
    {
        return 'Ricarica il file dalla scheda a cui è allegato (documento, socio, progetto, logo) oppure elimina l\'allegato. Se mancano molti file, controlla il backup della cartella storage.';
    }

    private function media(object $riga): Media
    {
        /** @var class-string<Media> $classe */
        $classe = config('media-library.media_model', Media::class);
        $attributi = (array) $riga;
        unset($attributi['associazione_id']);

        return (new $classe)->newFromBuilder($attributi);
    }
}
