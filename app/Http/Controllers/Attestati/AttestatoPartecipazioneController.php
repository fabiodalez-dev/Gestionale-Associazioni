<?php

namespace App\Http\Controllers\Attestati;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\Socio;
use App\Services\Attestati\AttestatiPartecipazione;
use App\Services\RegistroAttivita\Annota;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Attestati di partecipazione di un evento o di un corso: modello, rilascio, invio e annullo. */
class AttestatoPartecipazioneController extends Controller
{
    public function __construct(private readonly AttestatiPartecipazione $attestati) {}

    public function evento(Evento $evento): View
    {
        return $this->pagina($evento);
    }

    public function corso(Corso $corso): View
    {
        return $this->pagina($corso);
    }

    private function pagina(Evento|Corso $attivita): View
    {
        Gate::authorize('update', $attivita);
        $rilasciati = $this->attestati->rilasciati($attivita)->with('socio')->orderByDesc('created_at')->orderBy('id')->paginate(50);
        $validi = $this->attestati->rilasciati($attivita)->where('valido', true)->count();

        return view('attestati.index', [
            'attivita' => $attivita,
            'corso' => $attivita instanceof Corso,
            'nome' => $attivita instanceof Corso ? $attivita->nome : $attivita->titolo,
            'rotte' => $this->rotte($attivita),
            'modello' => $attivita->attestato ?? [],
            'svolti' => $this->attestati->svolti($attivita)->count(),
            'daRilasciare' => $attivita->attestato === null ? null
                : $this->attestati->daRilasciare($attivita)->orderBy('cognome')->orderBy('nome')->orderBy('id')->paginate(50, ['*'], 'presenti'),
            'rilasciati' => $rilasciati,
            // Chi ha l'attestato ma non risulta più tra i presenti: decide la segreteria
            'ancoraPresenti' => $this->attestati->presenti($attivita)->whereIn('soci.id', $rilasciati->pluck('socio_id'))->pluck('soci.id')->all(),
            'validi' => $validi,
            'daInviare' => $this->attestati->rilasciati($attivita)->where('valido', true)->whereNull('inviato_il')->count(),
            'gruppi' => (int) ceil($validi / AttestatiPartecipazione::PER_SCARICO),
        ]);
    }

    public function modello(Request $request): RedirectResponse
    {
        $attivita = $this->attivita($request);
        $dati = $request->validate([
            'titolo' => ['required', 'string', 'max:150'],
            'ore' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.25', 'max:9999'],
            'testo' => ['nullable', 'string', 'max:1500'],
            'firmatario' => ['nullable', 'string', 'max:150'],
            'ruolo' => ['nullable', 'string', 'max:100'],
            'minimo' => $attivita instanceof Corso ? ['required', 'integer', 'between:1,1000'] : ['exclude'],
        ], [], ['firmatario' => 'nome di chi firma', 'ruolo' => 'ruolo di chi firma', 'minimo' => 'numero minimo di lezioni']);
        $attivita->update(['attestato' => $dati + ['ore' => null, 'testo' => null, 'firmatario' => null, 'ruolo' => null]]);

        return $this->indietro($attivita, 'Modello salvato. Gli attestati già rilasciati non cambiano.');
    }

    public function store(Request $request): RedirectResponse
    {
        $attivita = $this->attivita($request);
        $dati = $request->validate(['socio_id' => ['nullable', 'uuid']]);
        $rilasciati = $this->attestati->rilascia($attivita, $dati['socio_id'] ?? null);

        return $this->indietro($attivita, match ($rilasciati) {
            0 => 'Nessun nuovo attestato da rilasciare.',
            1 => 'Attestato rilasciato.',
            default => "Attestati rilasciati: {$rilasciati}.",
        });
    }

    public function invia(Request $request): RedirectResponse
    {
        $attivita = $this->attivita($request);
        $esito = $this->attestati->invia($attivita, $this->associazione($attivita));
        Annota::invio($attivita, 'Attestati di partecipazione', $esito['inviate']);

        return $this->indietro($attivita, "Email in partenza: {$esito['inviate']}.".($esito['senza_email'] > 0 ? " Senza un indirizzo a cui scrivere: {$esito['senza_email']}." : ''));
    }

    public function scaricaTutti(Request $request): Response
    {
        $attivita = $this->attivita($request);
        $gruppo = max(1, $request->integer('gruppo', 1));
        $attestati = $this->attestati->rilasciati($attivita)->where('valido', true)
            ->orderBy(Socio::query()->withoutGlobalScopes()->select('cognome')->whereColumn('soci.id', 'attestati_partecipazione.socio_id'))->orderBy('id')
            ->forPage($gruppo, AttestatiPartecipazione::PER_SCARICO);

        // Il conto di Annota non guarda i gruppi; un gruppo vuoto non dà nessun file
        $quanti = count((clone $attestati)->pluck('id'));
        if ($quanti > 0) {
            Annota::esportazione($attivita, 'Attestati di partecipazione', $quanti);
        }

        return $this->attestati->scarica($this->associazione($attivita), $attestati, 'attestati'.($gruppo > 1 ? '_'.$gruppo : ''));
    }

    public function scarica(Request $request): Response
    {
        $attivita = $this->attivita($request);
        $attestato = $this->attestato($request, $attivita);
        abort_unless((bool) $attestato->valido, 404);

        return $this->attestati->scarica($this->associazione($attivita), AttestatoPartecipazione::query()->whereKey($attestato->id), 'attestato');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $attivita = $this->attivita($request);
        $this->attestati->annulla($this->attestato($request, $attivita));

        return $this->indietro($attivita, 'Attestato annullato. Chi controlla il codice lo vede annullato.');
    }

    private function attivita(Request $request): Evento|Corso
    {
        $attivita = $request->route('corso') !== null
            ? Corso::query()->findOrFail($request->route('corso'))
            : Evento::query()->findOrFail($request->route('evento'));
        Gate::authorize('update', $attivita);

        return $attivita;
    }

    private function attestato(Request $request, Evento|Corso $attivita): AttestatoPartecipazione
    {
        return $this->attestati->rilasciati($attivita)->findOrFail($request->route('attestato'));
    }

    private function associazione(Evento|Corso $attivita): Associazione
    {
        return Associazione::query()->findOrFail($attivita->associazione_id);
    }

    private function rotte(Evento|Corso $attivita): string
    {
        return $attivita instanceof Corso ? 'corsi.attestati.' : 'eventi.attestati.';
    }

    private function indietro(Evento|Corso $attivita, string $messaggio): RedirectResponse
    {
        return redirect()->route($this->rotte($attivita).'index', $attivita->id)->with('success', $messaggio);
    }
}
