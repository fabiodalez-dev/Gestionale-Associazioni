<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Http\Requests\Soci\TesseramentoSportivoRequest;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Services\Soci\SocioActivityLogger;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

/**
 * Tesseramenti sportivi nel tab Tesseramento della scheda socio (#100).
 * Sono dati del socio: aggiungere, modificare ed eliminare richiede
 * soci.update sul socio. Il binding di {socio} e di {tesseramento} passa
 * dai global scope (id di altre associazioni → 404) e il tesseramento deve
 * appartenere al socio dell'URL.
 */
class TesseramentoSportivoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly SocioActivityLogger $activityLogger) {}

    public function store(TesseramentoSportivoRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('update', $socio);

        $tesseramento = TesseramentoSportivo::create($request->validated() + [
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
        ]);

        $this->activityLogger->log(
            $socio,
            SocioActivityLogger::TIPO_TESSERAMENTO_SPORTIVO,
            'Aggiunto tesseramento sportivo: '.$this->descrivi($tesseramento),
            ['tesseramento_sportivo_id' => $tesseramento->id]
        );

        return $this->allaScheda($socio, 'Tesseramento sportivo aggiunto.');
    }

    public function update(TesseramentoSportivoRequest $request, Socio $socio, TesseramentoSportivo $tesseramento): RedirectResponse
    {
        $this->authorize('update', $socio);

        abort_unless($tesseramento->socio_id === $socio->id, 404);

        $tesseramento->update($request->validated());

        if ($tesseramento->wasChanged()) {
            $this->activityLogger->log(
                $socio,
                SocioActivityLogger::TIPO_TESSERAMENTO_SPORTIVO,
                'Modificato tesseramento sportivo: '.$this->descrivi($tesseramento),
                ['tesseramento_sportivo_id' => $tesseramento->id]
            );
        }

        return $this->allaScheda($socio, 'Tesseramento sportivo aggiornato.');
    }

    public function destroy(Socio $socio, TesseramentoSportivo $tesseramento): RedirectResponse
    {
        $this->authorize('update', $socio);

        abort_unless($tesseramento->socio_id === $socio->id, 404);

        $descrizione = $this->descrivi($tesseramento);
        $tesseramento->delete();

        $this->activityLogger->log(
            $socio,
            SocioActivityLogger::TIPO_TESSERAMENTO_SPORTIVO,
            'Eliminato tesseramento sportivo: '.$descrizione
        );

        return $this->allaScheda($socio, 'Tesseramento sportivo eliminato.');
    }

    private function descrivi(TesseramentoSportivo $tesseramento): string
    {
        return collect([
            $tesseramento->enteCompleto(),
            $tesseramento->disciplina,
            $tesseramento->stagione,
            $tesseramento->numero_tessera ? 'n. '.$tesseramento->numero_tessera : null,
        ])->filter()->implode(', ');
    }

    private function allaScheda(Socio $socio, string $messaggio): RedirectResponse
    {
        return redirect()
            ->route('soci.show', [$socio, 'tab' => 'tesseramento'])
            ->with('success', $messaggio);
    }
}
