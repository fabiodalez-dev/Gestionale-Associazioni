<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\Controller;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\RimborsoPrenotazione;
use App\Models\Turno;
use App\Models\Utente;
use App\Services\Prenotazioni\AvvisiCambioEvento;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\RegistroAttivita\Annota;
use App\Services\SpaziRisorse\ConflittoSpazioEvento;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Annullo e rinvio di un evento: prima si vede chi verrà avvisato e quanto
 * c'è da rimborsare, poi si conferma. Chi modifica l'evento può farlo.
 */
class CambioEventoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly PrenotazioneService $prenotazioni) {}

    public function show(Evento $evento, AvvisiCambioEvento $avvisi): View
    {
        $this->authorize('update', $evento);
        $aperte = $evento->prenotazioni()->whereNotIn('stato', [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA])->with('pagamenti')->get();

        return view('eventi.cambio', [
            'evento' => $evento,
            'ammesso' => ! $evento->isAnnullato() && PrenotazioneService::cambioAmmesso($evento),
            'aperte' => $aperte->count(),
            'versato' => $aperte->sum(fn (Prenotazione $p) => $p->versato()),
            'senzaRisposta' => $aperte->where('rinvio_risposta', Prenotazione::RINVIO_ATTESA)->count(),
            'soci' => $evento->isAnnullato() ? 0 : $avvisi->soci($evento)->count(),
            'turni' => Turno::query()->where('evento_id', $evento->id)->count(),
            'daRimborsare' => RimborsoPrenotazione::query()->daFare()->where('evento_id', $evento->id)->count(),
        ]);
    }

    public function annulla(Request $request, Evento $evento): RedirectResponse
    {
        $this->authorize('update', $evento);
        $dati = $request->validate([
            'motivo_annullo' => ['required', 'string', 'max:300'],
            'avvisa' => ['boolean'],
        ], [], ['motivo_annullo' => 'motivo']);
        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $esito = $this->prenotazioni->annullaEvento($evento, trim($dati['motivo_annullo']), $utente, $request->boolean('avvisa'));
        } catch (PrenotazioneException $e) {
            return redirect()->route('eventi.cambio.show', $evento)->with('error', $e->getMessage());
        }

        // Chi ha prenotato riceve sempre l'email, oltre agli avvisi ai soci
        Annota::invio($evento, 'Annullamento dell\'evento', $esito['prenotazioni'] + $esito['avvisi']);
        $testo = 'Evento annullato. Prenotazioni annullate: '.$esito['prenotazioni'].'.';
        $testo .= $esito['rimborsi'] > 0 ? ' Rimborsi da fare: '.$esito['rimborsi'].'.' : '';
        $testo .= $esito['ingressi'] > 0 ? ' Ingressi restituiti ai carnet: '.$esito['ingressi'].'.' : '';
        $testo .= $esito['avvisi'] > 0 ? ' Avvisi ai soci in coda: '.$esito['avvisi'].'.' : '';

        return redirect()->route('eventi.cambio.show', $evento)->with('success', $testo);
    }

    public function rinvia(Request $request, Evento $evento, ConflittoSpazioEvento $spazi): RedirectResponse
    {
        $this->authorize('update', $evento);
        $dati = $request->validate([
            'nuova_data' => ['required', 'date', 'after:'.OraItaliana::adesso()->toDateTimeString()],
            'nuova_fine' => ['nullable', 'date', 'after:nuova_data'],
            'entro' => ['required', 'date', 'after_or_equal:'.OraItaliana::oggi()->toDateString(), 'before:nuova_data'],
            'messaggio' => ['nullable', 'string', 'max:500'],
            'avvisa' => ['boolean'],
        ], ['nuova_data.after' => 'La nuova data deve essere nel futuro.', 'entro.before' => 'Il termine per rispondere deve essere prima della nuova data.'], ['nuova_fine' => 'nuova fine', 'entro' => 'termine per rispondere']);
        $inizio = Carbon::parse($dati['nuova_data']);
        if ($inizio->equalTo($evento->data_evento)) {
            return redirect()->route('eventi.cambio.show', $evento)->withInput()->withErrors(['nuova_data' => 'La nuova data è uguale a quella di prima.']);
        }

        try {
            $esito = $this->prenotazioni->rinviaEvento(
                $evento,
                $inizio,
                filled($dati['nuova_fine'] ?? null) ? Carbon::parse($dati['nuova_fine']) : null,
                Carbon::parse($dati['entro'])->startOfDay(),
                filled($dati['messaggio'] ?? null) ? trim($dati['messaggio']) : null,
                $request->boolean('avvisa'),
            );
        } catch (PrenotazioneException $e) {
            return redirect()->route('eventi.cambio.show', $evento)->with('error', $e->getMessage());
        }

        Annota::invio($evento, 'Rinvio dell\'evento', $esito['prenotazioni'] + $esito['avvisi']);
        $risposta = redirect()->route('eventi.cambio.show', $evento)->with('success', 'Evento rinviato. Prenotazioni in attesa di risposta: '.$esito['prenotazioni'].'.'
            .($esito['avvisi'] > 0 ? ' Avvisi ai soci in coda: '.$esito['avvisi'].'.' : ''));
        $conflitti = $spazi->perEvento($evento->refresh());

        return $conflitti === [] ? $risposta : $risposta->with('warning', 'Attenzione: lo spazio risulta già occupato. Conflitti: '.implode('; ', $conflitti).'.');
    }
}
