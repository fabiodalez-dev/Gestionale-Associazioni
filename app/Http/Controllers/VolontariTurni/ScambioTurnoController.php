<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Models\ScambioTurno;
use App\Models\Socio;
use App\Models\TurnoAssegnazione;
use App\Services\VolontariTurni\SostituzioniTurno;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Area soci: cercare un sostituto per un proprio turno, prenderne uno o scambiarlo. */
class ScambioTurnoController extends Controller
{
    public function __construct(private readonly SostituzioniTurno $sostituzioni) {}

    public function cerca(Request $request, TurnoAssegnazione $assegnazione): RedirectResponse
    {
        $socio = $this->socio($request);
        abort_unless($assegnazione->socio_id === $socio->id, 403);
        $avvisati = $this->sostituzioni->cerca($assegnazione, $socio);

        return $this->fatto('Richiesta aperta. '.match ($avvisati) {
            0 => 'Nessun avviso è partito: se è urgente senti l\'organizzazione.',
            1 => 'Abbiamo avvisato un volontario.',
            default => "Abbiamo avvisato {$avvisati} volontari.",
        }.' Finché nessuno lo prende il turno resta tuo.');
    }

    public function annulla(Request $request, ScambioTurno $scambio): RedirectResponse
    {
        $this->sostituzioni->annulla($scambio, $this->socio($request));

        return $this->fatto('Richiesta chiusa: il turno resta tuo.');
    }

    public function accetta(Request $request, ScambioTurno $scambio): RedirectResponse
    {
        return $this->fatto($this->sostituzioni->accetta($scambio, $this->socio($request))
            ? 'Il turno è tuo. Grazie!'
            : 'Grazie! Manca l\'ok dell\'organizzazione: ti avvisiamo noi.');
    }

    public function proponi(Request $request, ScambioTurno $scambio): RedirectResponse
    {
        $dati = $request->validate(['in_cambio' => ['required', 'uuid']], [], ['in_cambio' => 'turno in cambio']);
        $this->sostituzioni->proponi($scambio, $this->socio($request), $dati['in_cambio']);

        return $this->fatto('Proposta inviata: i turni cambiano solo se l\'altra persona dice di sì.');
    }

    public function accettaScambio(Request $request, ScambioTurno $scambio): RedirectResponse
    {
        $dati = $request->validate(['in_cambio' => ['required', 'uuid']]);

        return $this->fatto($this->sostituzioni->accettaScambio($scambio, $this->socio($request), $dati['in_cambio'])
            ? 'Turni scambiati.'
            : 'Manca l\'ok dell\'organizzazione: fino ad allora ognuno tiene il suo turno.');
    }

    public function lascia(Request $request, ScambioTurno $scambio): RedirectResponse
    {
        $this->sostituzioni->lascia($scambio, $this->socio($request));

        return $this->fatto('Va bene: i turni restano come prima.');
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');
        abort_unless($this->sostituzioni->attive($socio->associazione_id), 404);

        return $socio;
    }

    private function fatto(string $messaggio): RedirectResponse
    {
        return redirect()->route('area-soci.volontariato')->with('success', $messaggio);
    }
}
