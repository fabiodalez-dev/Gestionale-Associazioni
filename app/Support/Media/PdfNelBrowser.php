<?php

namespace App\Support\Media;

use App\Http\Controllers\AllegatiController;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Un PDF caricato, aperto nel browser senza script. I permessi li controlla
 * chi la chiama.
 */
final class PdfNelBrowser
{
    public static function rispondi(Media $documento): StreamedResponse
    {
        $nome = AllegatiController::nomeAllegato($documento);
        // La riga può restare senza file, per esempio dopo un ripristino
        $flusso = rescue(fn () => Storage::disk($documento->disk)->readStream($documento->getPathRelativeToRoot()), report: false);
        abort_unless(is_resource($flusso), 404);

        return response()->stream(function () use ($flusso): void {
            fpassthru($flusso);
            fclose($flusso);
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', $nome, 'documento.pdf'),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "script-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        ]);
    }
}
