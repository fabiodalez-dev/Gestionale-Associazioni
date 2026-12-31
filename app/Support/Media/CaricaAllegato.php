<?php

namespace App\Support\Media;

use App\Http\Controllers\AllegatiController;
use App\Models\Verbale;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\HasMedia;

/**
 * Salva un file nella collezione "allegati" di un modello con HaAllegati. Su
 * disco va un nome casuale con l'estensione ricavata dal contenuto; il nome
 * scelto da chi carica resta solo come etichetta (elenco e download).
 */
final class CaricaAllegato
{
    /** SHA-256 del file com'è arrivato: su disco le immagini vengono ridotte. */
    public const IMPRONTA = 'sha256';

    /** @param  array<string, string>  $extra  altre proprietà da salvare con il file */
    public static function su(Model&HasMedia $modello, UploadedFile $file, ?string $utenteId = null, array $extra = []): void
    {
        $impronta = hash_file('sha256', $file->getRealPath());
        // Solo le immagini (JPEG, PNG, WebP) vengono ridotte e ripulite
        RiduciImmagine::applica($file);

        $allegato = $modello->addMedia($file)
            ->usingName(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))
            ->usingFileName(NomeFileSicuro::per($file, '', explode(',', AllegatiController::ESTENSIONI)))
            ->withCustomProperties(array_filter([
                'caricato_da' => $utenteId,
                self::IMPRONTA => $impronta,
                'nome_originale' => self::etichetta($file->getClientOriginalName()),
            ] + $extra))
            ->toMediaCollection(Verbale::COLLEZIONE_ALLEGATI);
        // Qui e non alla creazione della riga: il file ora c'è, e chi riceve l'avviso lo può scaricare
        app(WebhookInUscita::class)->modificato($allegato->setRelation('model', $modello), true);
        app(WebhookInUscita::class)->allegatiCambiati($modello);
    }

    /** Nome originale ripulito da separatori di percorso e caratteri di controllo. */
    public static function etichetta(string $nome): string
    {
        $nome = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '-', $nome));

        return $nome !== '' ? mb_substr($nome, 0, 200) : 'allegato';
    }
}
