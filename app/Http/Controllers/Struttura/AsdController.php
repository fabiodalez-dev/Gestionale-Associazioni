<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\AsdRequest;
use App\Http\Requests\Struttura\ProlungaTessereStagioneRequest;
use App\Services\Asd\ProlungaTessereStagione;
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

        $attuali = $associazione->asd();

        $associazione->asd()->aggiorna([
            'attiva' => $request->boolean('attiva'),
            'tipo_ente' => $request->validated('tipo_ente'),
            'certificati_promemoria_prima' => (string) $request->validated('certificati_promemoria_prima'),
            'certificati_promemoria_dopo' => (string) $request->validated('certificati_promemoria_dopo'),
            'certificato_blocco_checkin' => $request->validated('certificato_blocco_checkin'),
            'certificato_eta_esenzione' => (int) $request->validated('certificato_eta_esenzione'),
            // Assente (form di una versione precedente): resta quello salvato
            'mese_inizio_stagione' => (int) ($request->validated('mese_inizio_stagione') ?? $attuali->mese_inizio_stagione),
            // Corsi e carnet (fase 3): assenti restano quelli salvati
            'certificato_blocco_ambito' => $request->validated('certificato_blocco_ambito') ?? $attuali->certificato_blocco_ambito,
            'carnet_senza_ingressi' => $request->validated('carnet_senza_ingressi') ?? $attuali->carnet_senza_ingressi,
            'carnet_scala_al_kiosk' => $request->has('carnet_scala_al_kiosk')
                ? $request->boolean('carnet_scala_al_kiosk')
                : $attuali->carnet_scala_al_kiosk,
            // Soglie dei compensi (fase 4): assenti restano quelle salvate
            'compensi_soglie' => $request->has('compensi_soglie')
                ? (array) ($request->validated('compensi_soglie') ?? [])
                : $attuali->compensi_soglie,
            // Moduli pubblici (fase 5): assenti restano quelli salvati
            'firma_modulo' => $request->validated('firma_modulo') ?? $attuali->firma_modulo,
            'certificato_modulo' => $request->validated('certificato_modulo') ?? $attuali->certificato_modulo,
        ]);

        return redirect()->route('configurazioni.index', ['section' => 'asd'])
            ->with('success', $associazione->asd()->attiva
                ? 'Impostazioni della modalità ASD/SSD salvate.'
                : 'Impostazioni salvate: la modalità ASD/SSD è spenta.');
    }

    /**
     * Porta a fine stagione le tessere dell'anno sociale in corso (e dei
     * successivi) che scadono prima: serve dopo il passaggio al
     * tesseramento a stagione o un cambio del mese di inizio.
     */
    public function prolungaTessere(ProlungaTessereStagioneRequest $request, ProlungaTessereStagione $prolunga): RedirectResponse
    {
        $associazione = $request->associazioneCorrente();
        abort_if($associazione === null, 404);

        $prolungate = $prolunga->prolunga($associazione);

        return back()->with('success', match ($prolungate) {
            0 => 'Nessuna tessera da prolungare.',
            1 => 'Una tessera portata a fine stagione.',
            default => "{$prolungate} tessere portate a fine stagione.",
        });
    }
}
