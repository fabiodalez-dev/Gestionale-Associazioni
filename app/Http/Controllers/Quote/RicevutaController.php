<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Controller;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Pagamenti\DetrazioneSportivaService;
use App\Services\Pagamenti\RicevutaService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ricevuta di pagamento in PDF (dompdf) — area amministrativa.
 *
 * Dal piano Vita sociale (f.21) la ricevuta è NUMERATA per anno
 * (tabella ricevute, una per quota): per le quote pagate prima della
 * funzionalità viene emessa on demand al primo download (idempotente).
 *
 * Se la ricevuta deve riportare la dicitura per la detrazione sportiva dei
 * ragazzi (#113) ma manca un codice fiscale, la segreteria non riceve un PDF
 * con un dato vuoto: torna alla scheda del socio con l'avviso di cosa manca,
 * da dove può comunque scaricarla senza dicitura (?senza_detrazione=1).
 */
class RicevutaController extends Controller
{
    use AuthorizesRequests;

    public function show(Request $request, Quota $quota, RicevutaService $ricevute, DetrazioneSportivaService $detrazione): Response|RedirectResponse
    {
        $this->authorize('view', $quota);

        if (! $quota->isPagata()) {
            return redirect()->route('quote.index')
                ->with('error', 'La ricevuta è disponibile solo per quote pagate.');
        }

        $ricevuta = $ricevute->emettiPerQuota($quota);

        if ($ricevuta === null) {
            return redirect()->route('quote.index')
                ->with('error', 'Impossibile generare la ricevuta per questa quota.');
        }

        $detrazione->completa($ricevuta);
        $mancanti = $detrazione->mancanti($ricevuta);
        $socio = Socio::query()->find($quota->socio_id);

        if ($mancanti !== [] && $socio !== null && ! $request->boolean('senza_detrazione')) {
            return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere'])
                ->with('warning', "La ricevuta n. {$ricevuta->numero_completo} deve riportare la dicitura per la detrazione delle spese sportive, ma manca "
                    .implode(', ', $mancanti).'. Completa la scheda del socio e scarica di nuovo la ricevuta.');
        }

        return response($ricevute->pdfContent($ricevuta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"',
        ]);
    }
}
