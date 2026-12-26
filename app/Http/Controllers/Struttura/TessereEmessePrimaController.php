<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\TessereEmessePrimaRequest;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\TessereEmessePrima;
use Illuminate\Http\RedirectResponse;

/**
 * Scelta per le tessere e le quote registrate prima dell'inizio dell'anno
 * sociale (configurazioni, sezione Tesseramento; issue #220).
 */
class TessereEmessePrimaController extends Controller
{
    public function __invoke(TessereEmessePrimaRequest $request, TessereEmessePrima $prima): RedirectResponse
    {
        $associazione = $request->associazioneCorrente();
        abort_if($associazione === null, 404);
        $annoSociale = AnnoSociale::per($associazione);
        abort_unless($annoSociale->sociale(), 404);

        $anno = (int) $request->validated('anno');
        $pagina = redirect()->route('configurazioni.index', ['section' => 'tesseramento']);

        if ($request->validated('scelta') === TessereEmessePrimaRequest::VALGONO_ANCORA) {
            $fatto = ['tessere' => $prima->valgonoAncora($associazione, $annoSociale, $anno)];
            $messaggio = $fatto['tessere'] === 0 ? 'Nessuna tessera da prolungare.'
                : 'Tessere portate alla fine dell\'anno sociale '.$annoSociale->etichetta($anno).': '.$fatto['tessere'].'.';
        } else {
            $fatto = $prima->passaAllAnnoPrima($associazione, $annoSociale, $anno);
            $messaggio = $fatto['soci'] === 0 ? 'Nessuna tessera da spostare.'
                : 'Passati '.($fatto['soci_anni_precedenti'] === 0 ? 'all\'anno sociale '.$annoSociale->etichetta($anno - 1) : 'all\'anno prima')
                    .': tessere '.$fatto['tessere'].', quote '.$fatto['quote'].'. '
                    .($fatto['soci_anni_precedenti'] === 0 ? '' : 'Anche gli anni precedenti per '.($fatto['soci_anni_precedenti'] === 1 ? 'un socio' : $fatto['soci_anni_precedenti'].' soci')
                        .', fino al '.$annoSociale->etichetta($anno - $fatto['anni']).'. ')
                    .'Questi soci ora possono rinnovare.';
        }

        if (array_sum($fatto) > 0) {
            // Le singole modifiche sono già nel registro: qui chi ha scelto che cosa
            activity()->performedOn($associazione)->causedBy($request->user())->event('tessere_emesse_prima')
                ->withProperties(['associazione_id' => $associazione->id, 'scelta' => $request->validated('scelta'), 'anno' => $anno] + $fatto)
                ->log('Scelta per le tessere emesse prima dell\'inizio dell\'anno sociale');
        }

        return $pagina->with('success', $messaggio);
    }
}
