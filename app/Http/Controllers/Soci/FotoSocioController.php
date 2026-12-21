<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Services\Soci\FotoNonElaborabileException;
use App\Services\Soci\FotoSocioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Foto del socio (medialibrary, disco privato): caricamento e rimozione con
 * "update", visualizzazione in formato tessera con "view".
 */
class FotoSocioController extends Controller
{
    public function __construct(private readonly FotoSocioService $foto) {}

    /** Nome casuale del JPEG salvato (l'estensione è sempre .jpg: il file è ricodificato). */
    public static function nomeFile(): string
    {
        return 'foto-'.bin2hex(random_bytes(12)).'.jpg';
    }

    public function store(Request $request, Socio $socio): RedirectResponse
    {
        Gate::authorize('update', $socio);

        $request->validate([
            'foto' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=150,min_height=150,max_width=8000,max_height=8000'],
        ], [
            'foto.image' => 'La foto deve essere un\'immagine JPG, PNG o WebP.',
            'foto.mimes' => 'La foto deve essere un\'immagine JPG, PNG o WebP.',
            'foto.max' => 'La foto supera i 5 MB.',
            'foto.dimensions' => 'La foto deve essere di almeno 150×150 pixel e al massimo 8000×8000.',
        ]);

        // Si salva solo il JPEG elaborato (raddrizzato, 4:5, senza metadati):
        // l'originale caricato, con EXIF e GPS, resta nel file temporaneo di PHP.
        try {
            $elaborata = $this->foto->elabora((string) $request->file('foto')->getRealPath());
        } catch (FotoNonElaborabileException $e) {
            throw ValidationException::withMessages(['foto' => $e->getMessage()]);
        }

        $socio->addMedia($elaborata)
            ->usingFileName(self::nomeFile())
            ->withCustomProperties([FotoSocioService::PROPRIETA_ELABORATA => true])
            ->toMediaCollection(Socio::COLLEZIONE_FOTO);

        return redirect()->route('soci.show', $socio)->with('success', 'Foto aggiornata.');
    }

    public function show(Socio $socio): BinaryFileResponse
    {
        Gate::authorize('view', $socio);

        $percorso = $socio->fotoPercorso();
        abort_if($percorso === null, 404);

        return response()->file($percorso, ['Cache-Control' => 'private, max-age=300']);
    }

    public function destroy(Socio $socio): RedirectResponse
    {
        Gate::authorize('update', $socio);

        $socio->clearMediaCollection(Socio::COLLEZIONE_FOTO);

        return redirect()->route('soci.show', $socio)->with('success', 'Foto rimossa.');
    }
}
