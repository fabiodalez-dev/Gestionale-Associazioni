<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Services\Accesso\PasskeySoci;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Passkey dei soci (#420): le chiama public/assets/js/passkey.js. */
class PasskeyController extends Controller
{
    public function __construct(private readonly PasskeySoci $passkey) {}

    /** Prima di entrare: la domanda a cui il dispositivo risponde con la sua firma. */
    public function perEntrare(Request $request): JsonResponse
    {
        abort_unless(PasskeySoci::daQualcheParte(), 404);

        return response()->json($this->passkey->perEntrare($request));
    }

    public function entra(Request $request): JsonResponse
    {
        abort_unless(PasskeySoci::daQualcheParte(), 404);
        $this->passkey->entra($request, $this->credenziale($request));

        return response()->json(['url' => $request->session()->pull('url.intended', route('area-soci.dashboard'))]);
    }

    public function perRegistrare(Request $request): JsonResponse
    {
        $socio = $this->socio($request);
        abort_unless(PasskeySoci::attive($socio->associazione), 404);
        $this->pretendiConferma($request, $socio);

        return response()->json($this->passkey->perRegistrare($request, $socio));
    }

    public function registra(Request $request): JsonResponse
    {
        $socio = $this->socio($request);
        abort_unless(PasskeySoci::attive($socio->associazione), 404);
        $nome = $request->validate(['nome' => ['nullable', 'string', 'max:100']])['nome'] ?? null;
        $this->passkey->registra($request, $socio, $this->credenziale($request), $nome);
        $request->session()->flash('success', 'Passkey aggiunta: dalla prossima volta puoi entrare senza password.');

        return response()->json(['url' => route('area-soci.profilo').'#passkey'], 201);
    }

    /** Si può togliere anche quando l'associazione le ha spente. */
    public function togli(Request $request, string $chiave): RedirectResponse
    {
        $socio = $this->socio($request);
        $passkey = $socio->passkeys()->findOrFail($chiave);
        $this->pretendiConferma($request, $socio);
        $passkey->delete();

        return redirect()->to(route('area-soci.profilo').'#passkey')->with('success', 'Passkey tolta. Eliminala anche dal dispositivo, o continuerà a proporla.');
    }

    private function pretendiConferma(Request $request, Socio $socio): void
    {
        $password = $request->input('password');
        if (! $this->passkey->confermato($request, $socio, is_string($password) ? $password : null)) {
            $messaggio = 'Scrivi la tua password attuale per confermare che sei tu.';
            // La seconda chiave dice allo script di far comparire il campo
            throw ValidationException::withMessages(['passkey' => $messaggio, 'passkey_password' => $messaggio]);
        }
    }

    /** @return array<string, mixed> */
    private function credenziale(Request $request): array
    {
        return $request->validate([
            'credenziale' => ['required', 'array'],
            'credenziale.id' => ['required', 'string', 'max:500'],
            'credenziale.rawId' => ['required', 'string', 'max:500'],
            'credenziale.type' => ['required', 'in:public-key'],
            'credenziale.response' => ['required', 'array'],
            'credenziale.response.*' => ['nullable'],
        ])['credenziale'];
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio */
        return $request->user('socio');
    }
}
