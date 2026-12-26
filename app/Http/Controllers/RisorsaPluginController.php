<?php

namespace App\Http\Controllers;

use App\Models\Utente;
use App\Services\Plugin\AmbitiPlugin;
use App\Services\Plugin\CaricaPlugin;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Fogli di stile, script e immagini nella cartella public/ di un plugin
 * acceso. La cartella plugins/ non è raggiungibile dal browser.
 */
class RisorsaPluginController extends Controller
{
    /** Niente HTML né SVG: aperti da soli eseguirebbero codice nel sito. */
    private const TIPI = [
        'css' => 'text/css', 'js' => 'text/javascript', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'woff2' => 'font/woff2',
    ];

    public function __invoke(string $nome, string $percorso, Request $request, CaricaPlugin $carica, AmbitiPlugin $ambiti): BinaryFileResponse
    {
        $plugin = $carica->caricati()[$nome] ?? abort(404);
        $utente = $request->user();
        abort_unless($utente instanceof Utente && $ambiti->valePer($nome, $utente), 404);
        $tipo = self::TIPI[strtolower(pathinfo($percorso, PATHINFO_EXTENSION))] ?? abort(404);
        $radice = realpath($plugin->cartella.'/public');
        $file = realpath($plugin->cartella.'/public/'.$percorso);
        // Il percorso vero, dopo «..» e collegamenti, deve restare lì dentro
        abort_unless($radice !== false && $file !== false && is_file($file) && str_starts_with($file, $radice.DIRECTORY_SEPARATOR), 404);

        return response()->file($file, ['Content-Type' => $tipo, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }
}
