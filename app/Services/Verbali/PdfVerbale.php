<?php

namespace App\Services\Verbali;

use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Models\Verbale;
use App\Services\Verifica\DocumentoVerificaService;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Response;

/** Il PDF di un verbale, uguale per la segreteria e per i soci: a loro mancano solo i nomi degli allegati. */
class PdfVerbale
{
    public function __construct(private readonly FirmaVerbale $firme, private readonly DocumentoVerificaService $verifiche) {}

    public function scarica(Verbale $verbale, ?string $copiaPer = null, bool $conAllegati = false): Response
    {
        return $this->documento($verbale, $copiaPer, $conAllegati)
            ->download('verbale-'.str($verbale->titolo)->slug()->limit(60, '').'-'.$verbale->data_riunione->format('Y-m-d').'.pdf');
    }

    /**
     * @param  string|null  $copiaPer  scritta ripetuta su ogni pagina di una copia a tempo
     * @param  bool  $conAllegati  gli allegati restano riservati alla segreteria, e un nome di file può dire molto
     */
    public function documento(Verbale $verbale, ?string $copiaPer = null, bool $conAllegati = false): Documento
    {
        // Il PDF è lo stesso per chiunque lo apra, anche da un browser entrato in un'altra associazione
        $tutti = fn (Relation $q) => $q->withoutGlobalScopes(['associazione', 'sede']);
        $verbale->load(['approvatoDa' => $tutti, 'evento' => $tutti, 'firmatari' => fn (Relation $q) => $tutti($q)->with(['socio' => $tutti, 'utente' => $tutti])]);

        return Pdf::loadView('documenti-verbali-scadenze.verbali.pdf', [
            'verbale' => $verbale,
            'associazione' => Associazione::query()->find($verbale->associazione_id),
            'copiaPer' => $copiaPer,
            'qr' => fn (DocumentoVerificabile $documento): string => $this->verifiche->qrPdf($documento),
        ] + ($conAllegati ? [] : ['allegati' => []]) + $this->firme->perPdf($verbale));
    }
}
