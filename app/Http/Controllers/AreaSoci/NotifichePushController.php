<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\IscrizionePush;
use App\Models\Socio;
use App\Services\Comunicazione\NotifichePush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Dispositivi del socio che ricevono le notifiche push.
 */
class NotifichePushController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validatore = Validator::make($request->all(), [
            'endpoint' => ['required', 'string', 'max:2000', fn (string $campo, mixed $valore, \Closure $errore) => NotifichePush::ammesso((string) $valore) ?: $errore('Browser non supportato.')],
            // Chiave P-256 di 65 byte e segreto di 16, in base64url
            'keys.p256dh' => ['required', 'string', 'regex:/^B[A-Za-z0-9_-]{86}=?$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}={0,2}$/'],
        ]);
        // Qui le eccezioni non diventano JSON: un reindirizzamento sembrerebbe riuscito alla pagina
        if ($validatore->fails()) {
            return response()->json(['errori' => $validatore->errors()], 422);
        }
        /** @var array{endpoint: string, keys: array{p256dh: string, auth: string}} $dati */
        $dati = $validatore->validated();
        /** @var Socio $socio */
        $socio = $request->user('socio');
        // Lo stesso telefono passa al socio che ha fatto l'accesso per ultimo
        IscrizionePush::allTenants()->updateOrCreate(['impronta' => hash('sha256', $dati['endpoint'])], [
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'endpoint' => $dati['endpoint'],
            'p256dh' => $dati['keys']['p256dh'],
            'auth' => $dati['keys']['auth'],
        ]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        IscrizionePush::query()->where('socio_id', $request->user('socio')?->getAuthIdentifier())->delete();

        return back()->with('success', 'Notifiche disattivate su tutti i tuoi dispositivi.');
    }
}
