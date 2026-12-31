<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Http\Controllers\AllegatiController;
use App\Models\Utente;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** File scaricati con una chiave o un token (#332): sempre come allegato, e resta traccia di chi li ha presi. */
trait FileApi
{
    /** @return array<string, string> */
    private function intestazioniFile(string $tipo): array
    {
        return ['Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private'];
    }

    /** Null se il file non c'è: controllato prima, perché a risposta iniziata si potrebbe solo mandare un file vuoto. */
    private function flusso(?Media $media): ?StreamedResponse
    {
        if ($media === null || ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
            return null;
        }

        return response()->streamDownload(function () use ($media): void {
            $stream = $media->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($media), $this->intestazioniFile($media->mime_type ?: 'application/octet-stream'));
    }

    private function registraScarico(Request $request, Model $di, string $cosa): void
    {
        $utente = $request->attributes->get('api_utente');
        $credenziale = $this->apiClient($request)->credenziale;

        activity('accessi')->causedBy($utente instanceof Utente ? $utente : null)->performedOn($di)->event('scaricato')
            ->log($cosa.' via API'.($credenziale === null ? '' : ' ('.$credenziale->etichetta().')'));
    }
}
