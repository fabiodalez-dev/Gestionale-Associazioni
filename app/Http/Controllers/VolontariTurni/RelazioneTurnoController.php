<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\TurnoContributo;
use App\Services\VolontariTurni\RelazioneTurno;
use App\Support\Media\TracciaGpx;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Relazione di fine turno (#422): la cura chi gestisce i turni, chi c'era può aggiungere la sua parte. */
class RelazioneTurnoController extends Controller
{
    public function __construct(private readonly RelazioneTurno $relazione) {}

    public function update(Request $request, Turno $turno): RedirectResponse
    {
        Gate::authorize('update', $turno);
        $dati = $this->relazione->valida($request);
        $this->relazione->scrivi($turno, $dati['nota'], $dati['file']);

        return redirect()->to(route('turni.show', $turno).'#relazione')->with('success', 'Relazione salvata.');
    }

    public function scarica(Turno $turno, int $media): StreamedResponse
    {
        Gate::authorize('view', $turno);
        $file = $this->file($turno, $media);
        $nome = AllegatiController::nomeAllegato($file);

        return TracciaGpx::e($file) ? TracciaGpx::scarica($file, $nome) : response()->streamDownload(function () use ($file): void {
            $flusso = $file->stream();
            fpassthru($flusso);
            fclose($flusso);
        }, $nome, ['Content-Type' => $file->mime_type ?: 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function elimina(Turno $turno, int $media): RedirectResponse
    {
        Gate::authorize('update', $turno);
        $this->file($turno, $media)->delete();

        return redirect()->to(route('turni.show', $turno).'#relazione')->with('success', 'File eliminato.');
    }

    public function eliminaContributo(Turno $turno, TurnoContributo $contributo): RedirectResponse
    {
        Gate::authorize('update', $turno);
        abort_unless($contributo->turno_id === $turno->id, 404);
        $contributo->delete();

        return redirect()->to(route('turni.show', $turno).'#relazione')->with('success', 'Racconto eliminato.');
    }

    /** Dall'area soci: solo chi era confermato, dal giorno del turno e per una settimana. */
    public function aggiungi(Request $request, TurnoAssegnazione $assegnazione): RedirectResponse
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');
        abort_unless($assegnazione->socio_id === $socio->id, 403);
        $turno = $assegnazione->turno;
        abort_if($turno === null, 404);
        if (! $assegnazione->isConfermata() || ! $turno->relazioneAperta()) {
            return redirect()->route('area-soci.volontariato')->with('error', 'Si può raccontare com\'è andata dal giorno del turno e per '.RelazioneTurno::GIORNI.' giorni, se eri tra i confermati.');
        }
        $dati = $this->relazione->valida($request);
        if ($dati['nota'] === '' && $dati['file'] === []) {
            return redirect()->route('area-soci.volontariato')->with('error', 'Scrivi qualcosa o scegli almeno un file.');
        }
        $this->relazione->aggiungi($turno, $socio, $dati['nota'], $dati['file']);

        return redirect()->route('area-soci.volontariato')->with('success', 'Grazie! La tua parte è nella relazione del turno.');
    }

    private function file(Turno $turno, int $id): Media
    {
        return $turno->relazione()->firstWhere('id', $id) ?? abort(404);
    }
}
