<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\AsdRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Configurazione della modalità ASD/SSD (sezione "Modalità ASD/SSD" delle
 * configurazioni, admin dell'associazione; issue #83).
 */
class AsdController extends Controller
{
    public function update(AsdRequest $request): RedirectResponse
    {
        $associazione = $request->associazioneCorrente();
        abort_if($associazione === null, 404);

        $associazione->asd()->aggiorna([
            'attiva' => $request->boolean('attiva'),
            'tipo_ente' => $request->validated('tipo_ente'),
            'certificati_promemoria_prima' => (string) $request->validated('certificati_promemoria_prima'),
            'certificati_promemoria_dopo' => (string) $request->validated('certificati_promemoria_dopo'),
            'certificato_blocco_checkin' => $request->validated('certificato_blocco_checkin'),
            'certificato_eta_esenzione' => (int) $request->validated('certificato_eta_esenzione'),
        ]);

        return redirect()->route('configurazioni.index', ['section' => 'asd'])
            ->with('success', $associazione->asd()->attiva
                ? 'Impostazioni della modalità ASD/SSD salvate.'
                : 'Impostazioni salvate: la modalità ASD/SSD è spenta.');
    }
}
