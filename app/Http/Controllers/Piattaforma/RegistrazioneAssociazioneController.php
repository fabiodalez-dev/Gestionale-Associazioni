<?php

namespace App\Http\Controllers\Piattaforma;

use App\Forms\RegistrazioneAssociazioneForm;
use App\Http\Controllers\Controller;
use App\Http\Requests\Piattaforma\RegistrazioneAssociazioneRequest;
use App\Models\RichiestaRegistrazione;
use App\Services\Piattaforma\RegistrazioneAssociazioni;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Iscrizione autonoma di un'associazione alla piattaforma (pagina pubblica).
 * Disponibile solo se il super admin ha scelto la modalità "revisione"
 * o "automatica" in Impostazioni di sistema → Registrazione.
 */
class RegistrazioneAssociazioneController extends Controller
{
    public function create(): View
    {
        abort_if(RichiestaRegistrazione::modalita() === 'disattivata', 404);

        return view('piattaforma.registrazione.create', [
            'form' => new RegistrazioneAssociazioneForm(RichiestaRegistrazione::class),
            'automatica' => RichiestaRegistrazione::modalita() === 'automatica',
        ]);
    }

    public function store(RegistrazioneAssociazioneRequest $request, RegistrazioneAssociazioni $registrazioni): RedirectResponse
    {
        abort_if(RichiestaRegistrazione::modalita() === 'disattivata', 404);

        $dati = $request->validated();

        // Risposta identica anche quando la richiesta non viene creata (email
        // dell'amministratore già in uso): niente oracolo sugli account esistenti
        $registrazioni->registra($dati, $request->ip());

        return redirect()->route('registrazione.inviata')
            ->with('registrazione_nome', $dati['nome'])
            ->with('registrazione_email', Str::lower($dati['admin_email']));
    }

    public function inviata(): View
    {
        return view('piattaforma.registrazione.inviata', [
            'nome' => session('registrazione_nome'),
            'email' => session('registrazione_email'),
            'fase' => 'conferma',
        ]);
    }

    /**
     * Link firmato ricevuto via email: conferma l'indirizzo dell'amministratore.
     */
    public function verifica(RichiestaRegistrazione $richiesta, RegistrazioneAssociazioni $registrazioni): View|RedirectResponse
    {
        $richiesta = $registrazioni->verifica($richiesta);

        if ($richiesta->stato === RichiestaRegistrazione::STATO_APPROVATA) {
            return redirect()->route('login')
                ->with('status', $richiesta->nome.' è attiva: '.($richiesta->conInvito() ? 'apri l\'invito che ti abbiamo mandato a '.$richiesta->admin_email.'.' : 'accedi con '.$richiesta->admin_email.' e la password che hai scelto.'));
        }

        return view('piattaforma.registrazione.inviata', [
            'nome' => $richiesta->nome,
            'email' => $richiesta->admin_email,
            'fase' => $richiesta->stato === RichiestaRegistrazione::STATO_RIFIUTATA ? 'rifiutata' : 'revisione',
        ]);
    }
}
