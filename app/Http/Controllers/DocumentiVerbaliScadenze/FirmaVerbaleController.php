<?php

namespace App\Http\Controllers\DocumentiVerbaliScadenze;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Services\Verbali\FirmaVerbale;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pagina in cui il firmatario legge il verbale e lo firma, aperta dal link
 * personale ricevuto via email: la firma dell'URL sostituisce il login.
 */
class FirmaVerbaleController extends Controller
{
    public function __construct(private readonly FirmaVerbale $firme) {}

    public function show(string $firmatario): Response
    {
        $firmatario = $this->trova($firmatario);
        /** @var Verbale $verbale */
        $verbale = $firmatario->verbale;

        return response()->view('firma-verbale', [
            'firmatario' => $firmatario,
            'verbale' => $verbale,
            'associazione' => $firmatario->associazione,
        ] + $this->firme->contenuto($verbale), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function allegato(string $firmatario, int $media): StreamedResponse
    {
        $file = $this->trova($firmatario)->verbale?->getMedia(Verbale::COLLEZIONE_ALLEGATI)->firstWhere('id', $media);
        abort_if($file === null, 404);

        return response()->streamDownload(function () use ($file): void {
            $stream = $file->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($file), ['Content-Type' => $file->mime_type ?: 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
    }

    public function codice(string $firmatario): RedirectResponse
    {
        $firmatario = $this->trova($firmatario);
        $this->conErroriNellaPagina($firmatario, fn () => $this->firme->mandaCodice($firmatario));

        return redirect()->to($firmatario->link())->with('success', 'Codice inviato per email. Vale 10 minuti.');
    }

    public function firma(Request $request, string $firmatario): RedirectResponse
    {
        $firmatario = $this->trova($firmatario);
        $this->conErroriNellaPagina($firmatario, function () use ($request, $firmatario): void {
            $dati = $request->validate([
                'codice' => ['required', 'digits:6'],
                'impronta' => ['required', 'string', 'size:64'],
                'letto' => ['accepted'],
            ], ['letto.accepted' => 'Conferma di aver letto il verbale.']);
            $this->firme->firma($firmatario, $dati['codice'], $dati['impronta'], $request);
        });

        return redirect()->to($firmatario->link())->with('success', 'Hai firmato il verbale.');
    }

    /** La pagina non manda il referrer: gli errori tornano al link personale. */
    private function conErroriNellaPagina(VerbaleFirmatario $firmatario, Closure $azione): void
    {
        try {
            $azione();
        } catch (ValidationException $e) {
            throw $e->redirectTo($firmatario->link());
        }
    }

    private function trova(string $id): VerbaleFirmatario
    {
        $senzaFiltri = fn ($q) => $q->withoutGlobalScopes();

        // Con il verbale nel cestino, o riaperto, il link non vale più
        return VerbaleFirmatario::allTenants()->whereNotNull('invitato_il')
            ->whereHas('verbale', fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at'))
            ->with(['verbale' => $senzaFiltri, 'socio' => $senzaFiltri, 'utente' => $senzaFiltri, 'associazione'])->findOrFail($id);
    }
}
