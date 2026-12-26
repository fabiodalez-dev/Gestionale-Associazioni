<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\AsdFiscoRequest;
use App\Http\Requests\Struttura\AsdRequest;
use App\Http\Requests\Struttura\ProlungaTessereStagioneRequest;
use App\Models\CategoriaMovimento;
use App\Services\Asd\ProlungaTessereStagione;
use App\Services\Tessere\AnnoSociale;
use App\Settings\AsdFiscoSettings;
use App\Settings\AsdSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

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
            'compensi_percentuale_avviso' => $request->validated('compensi_percentuale_avviso') ?? $attuali->compensi_percentuale_avviso,
            // Moduli pubblici (fase 5): assenti restano quelli salvati
            'firma_modulo' => $request->validated('firma_modulo') ?? $attuali->firma_modulo,
            'certificato_modulo' => $request->validated('certificato_modulo') ?? $attuali->certificato_modulo,
            // Familiari nell'iscrizione dal sito (fase 8): assente resta quello salvato
            'familiari_modulo' => $request->validated('familiari_modulo') ?? $attuali->familiari_modulo,
            'cf_tutore_modulo' => $request->validated('cf_tutore_modulo') ?? $attuali->cf_tutore_modulo,
            // Widget dei carnet in esaurimento (fase 6): assente resta quella salvata
            'carnet_soglia_avviso' => $request->validated('carnet_soglia_avviso') ?? $attuali->carnet_soglia_avviso,
            'carnet_giorni_scadenza' => $request->validated('carnet_giorni_scadenza') ?? $attuali->carnet_giorni_scadenza,
        ]);

        // Una SSD parte con IVA e nota per la detrazione accese (issue #116),
        // solo finché le impostazioni fiscali non sono mai state salvate:
        // una scelta già fatta non si tocca.
        $fiscoAcceso = false;
        if ($associazione->asd()->attiva
            && $associazione->asd()->tipo_ente === AsdSettings::TIPO_SSD
            && ! AsdFiscoSettings::giaSalvate($associazione)) {
            $associazione->asdFisco()->aggiorna(['iva_attiva' => true, 'detrazione_attiva' => true]);
            $fiscoAcceso = true;
        }

        $messaggio = $associazione->asd()->attiva
            ? 'Impostazioni della modalità ASD/SSD salvate.'
            : 'Impostazioni salvate: la modalità ASD/SSD è spenta.';
        if ($fiscoAcceso) {
            $messaggio .= ' Per una SSD sono attive l\'IVA sulle categorie commerciali e la nota per la detrazione: si cambiano in "Ricevute e fisco".';
        }

        return redirect()->route('configurazioni.index', ['section' => 'asd'])
            ->with('success', $messaggio);
    }

    /**
     * Impostazioni fiscali (fase 6) e natura delle categorie di prima nota.
     * Valgono per le ricevute emesse da qui in avanti: quelle già emesse
     * conservano i testi e i dati del momento dell'emissione.
     */
    public function fisco(AsdFiscoRequest $request): RedirectResponse
    {
        $associazione = $request->associazioneCorrente();
        abort_if($associazione === null, 404);

        DB::transaction(function () use ($request, $associazione): void {
            $associazione->asdFisco()->aggiorna([
                'detrazione_attiva' => $request->boolean('detrazione_attiva'),
                'detrazione_testo' => (string) $request->validated('detrazione_testo'),
                'detrazione_attivita' => (string) $request->validated('detrazione_attivita'),
                'detrazione_eta_min' => (int) $request->validated('detrazione_eta_min'),
                'detrazione_eta_max' => (int) $request->validated('detrazione_eta_max'),
                'detrazione_categorie' => (array) ($request->validated('detrazione_categorie') ?? []),
                'detrazione_metodi_esclusi' => (array) ($request->validated('detrazione_metodi_esclusi') ?? []),
                'ricevuta_piede' => (string) $request->validated('ricevuta_piede'),
                'iva_attiva' => $request->boolean('iva_attiva'),
                'aliquota_iva_default' => (float) $request->validated('aliquota_iva_default'),
                'nota_commerciale' => (string) $request->validated('nota_commerciale'),
            ]);

            foreach ((array) ($request->validated('categorie_natura') ?? []) as $id => $natura) {
                CategoriaMovimento::query()
                    ->where('associazione_id', $associazione->id)
                    ->whereKey((string) $id)
                    // Il modulo manda tutte le categorie: è una scelta solo se la natura cambia
                    ->where('natura', '!=', $natura)
                    ->update(['natura' => $natura, 'natura_scelta' => true]);
            }
        });

        return redirect()->route('configurazioni.index', ['section' => 'asd'])
            ->with('success', 'Impostazioni fiscali salvate. Valgono per le ricevute emesse da ora.');
    }

    /**
     * Porta a fine stagione (o a fine anno sociale, issue #220) le tessere
     * dell'anno in corso e dei successivi che scadono prima: serve dopo il
     * cambio del tipo di scadenza o del giorno di inizio. La stagione vale
     * solo con la modalità ASD/SSD, l'anno sociale per tutte.
     */
    public function prolungaTessere(ProlungaTessereStagioneRequest $request, ProlungaTessereStagione $prolunga): RedirectResponse
    {
        $associazione = $request->associazioneCorrente();
        abort_if($associazione === null, 404);

        $sociale = AnnoSociale::per($associazione)->sociale();
        abort_unless($sociale || $associazione->asd()->attiva, 404);

        $prolungate = $prolunga->prolunga($associazione);
        $fine = $sociale ? 'fine anno sociale' : 'fine stagione';

        return back()->with('success', match ($prolungate) {
            0 => 'Nessuna tessera da prolungare.',
            1 => "Una tessera portata a {$fine}.",
            default => "{$prolungate} tessere portate a {$fine}.",
        });
    }
}
