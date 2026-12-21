<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Integrita\IntegritaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Pagina "Integrità dei dati" (issue #67): anomalie dell'associazione in
 * sessione e riparazione di quelle riparabili. Riservata a super admin e
 * admin dell'associazione; la riparazione tocca solo l'associazione corrente.
 */
class IntegritaController extends Controller
{
    public function __construct(private readonly IntegritaService $integrita) {}

    public function index(Request $request): View
    {
        $associazioneId = $this->autorizza($request);

        return view('admin.integrita.index', [
            'anomalie' => $associazioneId !== null ? $this->integrita->rileva($associazioneId) : null,
            'riepilogo' => $this->integrita->riepilogoSalvato(),
        ]);
    }

    public function ripara(Request $request): RedirectResponse
    {
        $associazioneId = $this->autorizza($request);
        $codice = (string) $request->validate(['codice' => ['required', 'string', 'max:60']])['codice'];

        if ($associazioneId === null) {
            return redirect()->route('integrita.index')->with('error', 'Seleziona prima un\'associazione.');
        }

        try {
            $sistemate = $this->integrita->ripara($codice, $associazioneId);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('integrita.index')->with('error', $e->getMessage());
        }

        return redirect()->route('integrita.index')->with('success', $sistemate === 1 ? 'Sistemata 1 anomalia.' : "Sistemate {$sistemate} anomalie.");
    }

    private function autorizza(Request $request): ?string
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente && ($utente->isSuperAdmin() || $utente->isAdminAssociazione()), 403);

        return Socio::currentAssociazioneId();
    }
}
