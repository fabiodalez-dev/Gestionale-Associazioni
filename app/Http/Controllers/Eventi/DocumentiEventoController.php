<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Evento;
use App\Support\Media\CaricaAllegato;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\PdfNelBrowser;
use App\Support\Media\TracciaGpx;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PDF e tracce GPX di un evento (#291, #324): programma, scheda dell'uscita, regolamento. Chi
 * guarda la pagina dell'evento li apre solo se l'evento è pubblicato.
 */
class DocumentiEventoController extends Controller
{
    use AuthorizesRequests;

    public function store(Request $request, Evento $evento): RedirectResponse
    {
        $this->authorize('update', $evento);

        $request->validate([
            'documenti' => ['required', 'array', 'max:'.Evento::DOCUMENTI_MAX],
            'documenti.*' => ['bail', 'file', 'max:10240', function (string $campo, mixed $file, \Closure $errore): void {
                if ($file instanceof UploadedFile && ! ($this->eTraccia($file) ? TracciaGpx::valida($file->getRealPath()) : $file->guessExtension() === 'pdf')) {
                    $errore($this->eTraccia($file) ? 'La traccia non è un file GPX valido.' : 'Si possono caricare solo PDF e tracce GPX.');
                }
            }],
        ], [], ['documenti.*' => 'documento']);
        /** @var array<int, UploadedFile> $file */
        $file = $request->file('documenti');
        if (count($file) + $evento->getMedia(Evento::COLLEZIONE_DOCUMENTI)->count() > Evento::DOCUMENTI_MAX) {
            throw ValidationException::withMessages(['documenti' => 'Un evento può avere al massimo '.Evento::DOCUMENTI_MAX.' documenti.']);
        }
        foreach ($file as $pdf) {
            $evento->addMedia($pdf)
                ->usingName(pathinfo($pdf->getClientOriginalName(), PATHINFO_FILENAME))
                ->usingFileName(NomeFileSicuro::per($pdf, 'documento-', ['pdf'], $this->eTraccia($pdf) ? 'gpx' : 'pdf'))
                ->withCustomProperties(['nome_originale' => CaricaAllegato::etichetta($pdf->getClientOriginalName())])
                ->toMediaCollection(Evento::COLLEZIONE_DOCUMENTI);
        }

        return redirect()->route('eventi.galleria.index', $evento)->with('success', count($file) === 1 ? 'Documento caricato.' : count($file).' documenti caricati.');
    }

    public function destroy(Evento $evento, int $media): RedirectResponse
    {
        $this->authorize('update', $evento);
        $documento = $this->documento($evento, $media);
        if ($evento->regolamento()?->id === $documento->id) {
            return redirect()->route('eventi.galleria.index', $evento)->with('error', 'Chi prenota deve leggere questo documento: prima toglilo da «Dati dei partecipanti».');
        }
        $documento->delete();

        return redirect()->route('eventi.galleria.index', $evento)->with('success', 'Documento eliminato.');
    }

    public function apri(Evento $evento, int $media): StreamedResponse
    {
        $this->authorize('view', $evento);

        return $this->servi($this->documento($evento, $media));
    }

    public function apriPubblico(Associazione $associazione, Evento $evento, int $media): StreamedResponse
    {
        abort_if($evento->associazione_id !== $associazione->id || $evento->stato_pubblicazione !== Evento::STATO_PUBBLICATO, 404);

        return $this->servi($this->documento($evento, $media));
    }

    private function eTraccia(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'gpx';
    }

    private function servi(Media $documento): StreamedResponse
    {
        return TracciaGpx::e($documento) ? TracciaGpx::scarica($documento, AllegatiController::nomeAllegato($documento)) : PdfNelBrowser::rispondi($documento);
    }

    private function documento(Evento $evento, int $id): Media
    {
        return $evento->getMedia(Evento::COLLEZIONE_DOCUMENTI)->firstWhere('id', $id) ?? abort(404);
    }
}
