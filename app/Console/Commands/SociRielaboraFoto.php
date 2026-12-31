<?php

namespace App\Console\Commands;

use App\Http\Controllers\Soci\FotoSocioController;
use App\Models\Socio;
use App\Services\Soci\FotoNonElaborabileException;
use App\Services\Soci\FotoSocioService;
use Illuminate\Console\Command;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Comando una tantum (issue #48): rielabora le foto dei soci caricate prima
 * di FotoSocioService. Gli originali avevano EXIF e spesso il GPS, che
 * finivano anche nell'export GDPR: ogni foto viene raddrizzata, ritagliata
 * in 4:5, ricodificata senza metadati e sostituita. Le foto già elaborate
 * (custom property "elaborata") vengono saltate, quindi si può rilanciare.
 */
class SociRielaboraFoto extends Command
{
    protected $signature = 'soci:rielabora-foto';

    protected $description = 'Rielabora le foto dei soci caricate prima dell\'elaborazione automatica (4:5, senza metadati EXIF/GPS)';

    public function handle(FotoSocioService $servizio): int
    {
        $elaborate = 0;
        $saltate = 0;
        $errori = 0;

        Media::query()
            ->where('collection_name', Socio::COLLEZIONE_FOTO)
            ->where('model_type', (new Socio)->getMorphClass())
            ->orderBy('id')
            ->get()
            ->each(function (Media $media) use ($servizio, &$elaborate, &$saltate, &$errori): void {
                if ($media->getCustomProperty(FotoSocioService::PROPRIETA_ELABORATA) === true) {
                    $saltate++;

                    return;
                }

                /** @var Socio|null $socio */
                $socio = Socio::withoutGlobalScopes()->withTrashed()->find($media->model_id);
                $percorso = $media->getPath();
                if ($socio === null || ! is_file($percorso)) {
                    $errori++;
                    $this->warn("Media {$media->id}: socio o file mancante");

                    return;
                }

                try {
                    $elaborata = $servizio->elabora($percorso);
                } catch (FotoNonElaborabileException $e) {
                    $errori++;
                    $this->warn("Media {$media->id}: {$e->getMessage()}");

                    return;
                }

                // singleFile: il nuovo media sostituisce (e cancella) l'originale
                $socio->addMedia($elaborata)
                    ->usingFileName(FotoSocioController::nomeFile())
                    ->withCustomProperties([FotoSocioService::PROPRIETA_ELABORATA => true])
                    ->toMediaCollection(Socio::COLLEZIONE_FOTO);
                $elaborate++;
            });

        $this->info("Foto rielaborate: {$elaborate}, già a posto: {$saltate}, con errori: {$errori}");

        // Qui perché ogni aggiornamento lancia già questo comando, anche partendo da una versione che non conosce l'altro
        $pubbliche = $this->call('app:pulisci-foto');

        return $errori > 0 || $pubbliche !== self::SUCCESS ? self::FAILURE : self::SUCCESS;
    }
}
