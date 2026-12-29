<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Accesso\LogSicurezza;
use App\Services\Accesso\SenzaPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Al posto della conferma della password, per chi non ne ha una: il codice dell'app di verifica. */
class ConfermaCodiceController extends Controller
{
    use ConfermaIdentita;

    public function __invoke(Request $request, SenzaPassword $senzaPassword): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        abort_unless($senzaPassword->conCodice($utente), 404);
        if (! $this->codiceDiRecupero($request, $utente)) {
            $this->confermaCodice($request, $utente);
        }
        $senzaPassword->confermata($request, $utente, false);

        return redirect()->intended(route('profile.show'));
    }

    /**
     * Chi ha perso il telefono deve poter spegnere la verifica in due passaggi:
     * anche qui vale un codice di recupero, una volta sola. Non basta invece
     * per le azioni delicate.
     */
    private function codiceDiRecupero(Request $request, Utente $utente): bool
    {
        $scritto = $request->input('codice');
        $chiave = 'conferma-identita:'.$utente->id;
        if (! is_string($scritto) || strlen(trim($scritto)) <= 10) {
            return false;
        }
        if (RateLimiter::tooManyAttempts($chiave, 5)) {
            throw ValidationException::withMessages(['codice' => 'Troppi tentativi: riprova tra qualche minuto.']);
        }
        foreach ($utente->recoveryCodes() as $codice) {
            if (hash_equals($codice, trim($scritto))) {
                $utente->replaceRecoveryCode($codice);
                RateLimiter::clear($chiave);

                return true;
            }
        }
        RateLimiter::hit($chiave, 600);
        LogSicurezza::scrivi('conferma_identita_fallita', 'web');
        throw ValidationException::withMessages(['codice' => 'Codice di recupero non corretto o già usato.']);
    }
}
