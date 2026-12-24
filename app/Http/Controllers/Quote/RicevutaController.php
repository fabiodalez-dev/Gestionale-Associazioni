<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Concerns\TornaAlleQuote;
use App\Http\Controllers\Controller;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Asd\NotaFiscaleRicevuta;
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
 * Modalità ASD/SSD (attiva, con la nota per la detrazione accesa): se la
 * nota per la detrazione delle spese sportive è in attesa di un codice fiscale, la segreteria non riceve un PDF senza nota:
 * torna alla scheda del socio con l'avviso di cosa manca e il link per
 * scaricarla comunque senza la nota (?senza_detrazione=1). Le ricevute dalle
 * aree riservate e per email si stampano senza la nota finché il dato manca.
 */
class RicevutaController extends Controller
{
    use AuthorizesRequests;
    use TornaAlleQuote;

    public function show(Request $request, Quota $quota, RicevutaService $ricevute, NotaFiscaleRicevuta $fisco): Response|RedirectResponse
    {
        $this->authorize('view', $quota);

        if (! $quota->isPagata()) {
            return $this->tornaAlleQuote($quota)
                ->with('error', 'La ricevuta è disponibile solo per quote pagate.');
        }

        $ricevuta = $ricevute->emettiPerQuota($quota);

        if ($ricevuta === null) {
            return $this->tornaAlleQuote($quota)
                ->with('error', 'Impossibile generare la ricevuta per questa quota.');
        }

        $mancanti = $fisco->completaDetrazione($ricevuta);
        if ($mancanti !== [] && ! $request->boolean('senza_detrazione')) {
            // Scheda del socio a cui è stata emessa la ricevuta
            $socio = Socio::query()->find($ricevuta->socio_id ?? $quota->socio_id);

            $da = $this->dallaSchedaSocio() ? ['da' => 'socio'] : [];

            return redirect()->to($socio !== null ? route('soci.show', ['socio' => $socio] + ($da !== [] ? ['tab' => 'quote-tessere'] : [])) : route('quote.index'))
                ->with('avviso_detrazione', [
                    'testo' => "La ricevuta n. {$ricevuta->numero_completo} deve riportare la nota per la detrazione delle spese sportive, ma manca "
                        .implode('; manca ', $mancanti).'. Poi scarica di nuovo la ricevuta: la nota si aggiunge da sola. '
                        .'Una copia già inviata per email o scaricata prima non ha la nota: va mandata di nuovo.',
                    'url_senza' => route('quote.ricevuta', ['quota' => $quota, 'senza_detrazione' => 1] + $da),
                    'url_pagante' => $fisco->attendeCodiceFiscalePagante($ricevuta) ? route('quote.ricevuta.pagante', ['quota' => $quota] + $da) : null,
                ]);
        }

        return response($ricevute->pdfContent($ricevuta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"',
        ]);
    }
}
