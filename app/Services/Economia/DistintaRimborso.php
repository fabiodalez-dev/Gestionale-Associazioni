<?php

namespace App\Services\Economia;

use App\Http\Controllers\Economia\RimborsoSpeseController;
use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Nota spese del volontario in PDF (#287). Al pagamento si salva con il
 * rimborso ed entra nell'archivio dei giustificativi; se il pagamento si
 * annulla sparisce. Prima è sempre fatta al momento, con lo stato di adesso.
 */
class DistintaRimborso
{
    public function pdf(RimborsoSpese $rimborso): string
    {
        $associazione = Associazione::query()->findOrFail($rimborso->associazione_id);
        $metodo = Movimento::allTenants()->where('origine_type', $rimborso->getMorphClass())->where('origine_id', $rimborso->id)->value('metodo');

        return Pdf::loadView('economia.rimborsi.distinta-pdf', [
            'rimborso' => $rimborso->load('deciso'),
            // Anche se il socio è nel cestino o di un'altra sede
            'socio' => $rimborso->socio()->withoutGlobalScopes()->first(),
            'associazione' => $associazione,
            'metodo' => RimborsoSpeseController::METODI[$metodo] ?? null,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])->setPaper('a4')->output();
    }

    public function salva(RimborsoSpese $rimborso): void
    {
        if ($rimborso->tipo !== RimborsoSpese::TIPO_SPESE || $rimborso->stato !== RimborsoSpese::STATO_PAGATO) {
            return;
        }
        $rimborso->addMediaFromString($this->pdf($rimborso))
            ->usingName('Nota spese')
            ->usingFileName(Str::random(40).'.pdf')
            ->withCustomProperties(['nome_originale' => $this->nomeFile($rimborso)])
            ->toMediaCollection(RimborsoSpese::COLLEZIONE_DISTINTA);
    }

    public function risposta(RimborsoSpese $rimborso): Response
    {
        $salvata = $rimborso->getFirstMedia(RimborsoSpese::COLLEZIONE_DISTINTA);
        // Il file può mancare, per esempio dopo un ripristino senza allegati: si rifà
        $pdf = $salvata === null ? null : rescue(fn () => Storage::disk($salvata->disk)->get($salvata->getPathRelativeToRoot()), report: false);
        if (! is_string($pdf) || $pdf === '') {
            $pdf = $this->pdf($rimborso);
            rescue(fn () => $this->salva($rimborso));
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->nomeFile($rimborso).'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function nomeFile(RimborsoSpese $rimborso): string
    {
        return 'nota-spese-'.OraItaliana::di($rimborso->created_at)?->format('Y-m-d').'-'.substr($rimborso->id, 0, 8).'.pdf';
    }
}
