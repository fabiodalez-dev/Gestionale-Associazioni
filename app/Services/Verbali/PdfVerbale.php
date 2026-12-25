<?php

namespace App\Services\Verbali;

use App\Models\Associazione;
use App\Models\Verbale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/** Il PDF di un verbale, uguale per la segreteria e per i soci. */
class PdfVerbale
{
    /** @param  string|null  $copiaPer  scritta ripetuta su ogni pagina di una copia a tempo */
    public function scarica(Verbale $verbale, ?string $copiaPer = null): Response
    {
        $verbale->load(['approvatoDa', 'firmatari.socio', 'firmatari.utente', 'evento']);

        return Pdf::loadView('documenti-verbali-scadenze.verbali.pdf', [
            'verbale' => $verbale,
            'associazione' => Associazione::query()->find($verbale->associazione_id),
            'copiaPer' => $copiaPer,
        ])->download('verbale-'.str($verbale->titolo)->slug()->limit(60, '').'-'.$verbale->data_riunione->format('Y-m-d').'.pdf');
    }
}
