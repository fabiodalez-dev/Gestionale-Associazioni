<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Services\Tessere\TesseraWallet;
use App\Settings\AccessoSettings;
use App\Settings\AreaSociSettings;
use App\Settings\AsdSettings;
use App\Settings\BeneficiariSettings;
use App\Settings\CorsiSettings;
use App\Settings\DettaturaSettings;
use App\Settings\GoogleCalendarSettings;
use App\Settings\SmsSettings;
use App\Settings\VolontariatoSettings;
use App\Settings\WalletSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Chiavi per Google Wallet, Apple Wallet e SMS.
 */
class ServiziEsterniController extends Controller
{
    use AuthorizesRequests;

    public function wallet(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $request->validate([
            'google_emittente' => ['nullable', 'digits_between:10,25'],
            'google_chiave' => ['nullable', 'file', 'max:20'],
            'apple_p12' => ['nullable', 'file', 'max:50', 'required_with:apple_intermedio'],
            'apple_password' => ['nullable', 'string', 'max:255'],
            'apple_intermedio' => ['nullable', 'file', 'max:20', 'required_with:apple_p12'],
        ], [], ['google_emittente' => 'ID emittente', 'google_chiave' => 'chiave JSON', 'apple_p12' => 'certificato .p12', 'apple_intermedio' => 'certificato intermedio']);

        $dati = ['google_emittente' => (string) $request->input('google_emittente')];
        try {
            if ($request->hasFile('google_chiave')) {
                [$dati['google_chiave_cifrata'], $dati['google_account']] = GoogleCalendarSettings::cifraCredenziali((string) $request->file('google_chiave')->get());
            }
            if ($request->hasFile('apple_p12')) {
                $dati += TesseraWallet::leggiCertificatoApple((string) $request->file('apple_p12')->get(), (string) $request->input('apple_password'), (string) $request->file('apple_intermedio')->get());
            }
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['wallet' => $e->getMessage()]);
        }
        if ($request->boolean('rimuovi_google')) {
            $dati = ['google_chiave_cifrata' => null, 'google_account' => null] + $dati;
        }
        if ($request->boolean('rimuovi_apple')) {
            $dati = ['apple_chiavi_cifrate' => null, 'apple_pass' => null, 'apple_team' => null, 'apple_scade_il' => null] + $dati;
        }
        $associazione->impostazioni(WalletSettings::class)->aggiorna($dati);

        return redirect()->route('configurazioni.index', ['section' => 'wallet'])->with('success', 'Impostazioni salvate.');
    }

    public function sms(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $dati = $request->validate([
            'account' => ['nullable', 'regex:/^AC[0-9a-f]{32}$/i'],
            'token' => ['nullable', 'string', 'max:100'],
            // Numero in formato internazionale o nome alfanumerico
            'mittente' => ['nullable', 'regex:/^(\+[0-9]{6,15}|[A-Za-z0-9 ]{1,11})$/', 'required_with:account'],
        ], ['account.regex' => 'L\'Account SID inizia con AC e ha 34 caratteri.', 'mittente.regex' => 'Scrivi un numero con il prefisso (+39…) o un nome di massimo 11 lettere e cifre.']);

        $nuovi = ['account' => (string) ($dati['account'] ?? ''), 'mittente' => (string) ($dati['mittente'] ?? '')];
        if (filled($dati['token'] ?? null)) {
            $nuovi['token_cifrato'] = Crypt::encryptString($dati['token']);
        } elseif ($nuovi['account'] === '') {
            $nuovi['token_cifrato'] = null;
        }
        $associazione->impostazioni(SmsSettings::class)->aggiorna($nuovi);

        return redirect()->route('configurazioni.index', ['section' => 'sms'])->with('success', 'Impostazioni salvate.');
    }

    public function accesso(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $associazione->impostazioni(AccessoSettings::class)->aggiorna(['link_email' => $request->boolean('link_email'), 'passkey' => $request->boolean('passkey'), 'oidc' => $request->boolean('oidc')]);
        $associazione->impostazioni(AreaSociSettings::class)->aggiorna(['vista_semplice' => $request->boolean('vista_semplice')]);

        return redirect()->route('configurazioni.index', ['section' => 'accesso'])->with('success', 'Impostazioni salvate.');
    }

    /** Corsi e laboratori senza modalità sportiva, con le opzioni dei carnet. */
    public function corsi(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $dati = $request->validate([
            'carnet_senza_ingressi' => ['required', Rule::in(array_keys(AsdSettings::MODALITA_CARNET))],
            'carnet_soglia_avviso' => ['required', 'integer', 'between:0,100'],
            'carnet_giorni_scadenza' => ['required', 'integer', 'min:0', 'max:'.AsdSettings::CARNET_GIORNI_SCADENZA_MASSIMI],
        ]);
        $associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => $request->boolean('attivi')]);
        $associazione->asd()->aggiorna($dati + ['carnet_scala_al_kiosk' => $request->boolean('carnet_scala_al_kiosk')]);

        return redirect()->route('configurazioni.index', ['section' => 'corsi'])->with('success', 'Impostazioni salvate.');
    }

    public function beneficiari(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $associazione->impostazioni(BeneficiariSettings::class)->aggiorna(['attivo' => $request->boolean('attivo'), 'solo_codice' => $request->boolean('solo_codice')]);

        return redirect()->route('configurazioni.index', ['section' => 'beneficiari'])->with('success', 'Impostazioni salvate.');
    }

    /** Dettatura vocale nei testi lunghi: spenta finché non si sceglie. */
    public function dettatura(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $associazione->impostazioni(DettaturaSettings::class)->aggiorna(['attiva' => $request->boolean('attiva')]);

        return redirect()->route('configurazioni.index', ['section' => 'dettatura'])->with('success', 'Impostazioni salvate.');
    }

    /** Sostituzioni dei turni tra volontari: spente finché non si scelgono. */
    public function volontariato(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $associazione->impostazioni(VolontariatoSettings::class)->aggiorna(['sostituti' => $request->boolean('sostituti'), 'approva_sostituti' => $request->boolean('approva_sostituti'), 'copertura_turni' => $request->boolean('copertura_turni')]);

        return redirect()->route('configurazioni.index', ['section' => 'volontariato'])->with('success', 'Impostazioni salvate.');
    }

    /** Area dell'istruttore in area soci: spenta finché non si sceglie. */
    public function areaIstruttori(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $associazione->impostazioni(CorsiSettings::class)->aggiorna(['area_istruttori' => $request->boolean('area_istruttori')]);

        return redirect()->route('configurazioni.index', ['section' => 'corsi'])->with('success', 'Impostazioni salvate.');
    }

    public function schedeMinori(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);
        $associazione->impostazioni(CorsiSettings::class)->aggiorna(['schede_minori' => $request->boolean('schede_minori')]);

        return redirect()->route('configurazioni.index', ['section' => 'corsi'])->with('success', 'Impostazioni salvate.');
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
