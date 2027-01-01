<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\AreaSoci\TesseraQrService;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Services\Tessere\TesseraWallet;
use App\Settings\WalletSettings;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class TessereController extends Controller
{
    public function index(Request $request, TesseraWallet $wallet): View
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        $tessere = $socio->tessere()
            ->orderByDesc('anno_validita')
            ->orderByDesc('data_emissione')
            ->get();

        // Nel telefono solo le tessere ancora valide
        $attive = $tessere->filter(fn (Tessera $t) => in_array($this->statoCalcolato($t), [Tessera::STATO_ATTIVA, 'In Scadenza'], true));

        return view('area-soci.tessere', [
            'google' => $attive->mapWithKeys(fn (Tessera $t) => [$t->id => $wallet->linkGoogle($t)])->filter(),
            'apple' => $socio->associazione?->impostazioni(WalletSettings::class)->apple() ? $attive->pluck('id')->all() : [],
            'socio' => $socio,
            'tessere' => $tessere,
            'statiCalcolati' => $tessere->mapWithKeys(
                fn (Tessera $t) => [$t->id => $this->statoCalcolato($t)]
            ),
        ]);
    }

    /**
     * Download PDF della tessera. Miglioramento rispetto al legacy (file
     * statico in uploads/ senza access-control): il file viene servito dallo
     * storage privato SOLO al socio proprietario; se non esiste viene
     * generato al volo con dompdf (QR incluso). Con una tessera disegnata il
     * socio scarica quella, in formato CR80.
     */
    public function pdf(Request $request, string $tesseraId, TesseraPdfRenderer $renderer): Response
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        /** @var Tessera $tessera */
        $tessera = $socio->tessere()->findOrFail($tesseraId);

        $filename = $this->nomeFilePdf($socio, $tessera);

        if ($socio->associazione !== null && $renderer->haDisegno($socio, $socio->associazione)) {
            return $renderer->render($tessera, FormatoStampaTessera::CR80, scarica: true, nome: $filename);
        }

        // Il file pre-generato è cercato con un nome che include il tenant:
        // lo stesso numero_socio esiste in più associazioni e il nome legacy
        // tessera_{numero}_{anno}.pdf avrebbe servito il PDF di un altro tenant.
        // basename() al punto d'uso: il path non può uscire da documents/
        $percorso = 'documents/'.basename($this->nomeFileArchivio($socio, $tessera));

        if (Storage::disk('local')->exists($percorso)) {
            return Storage::disk('local')->download($percorso, $filename);
        }

        $pdf = Pdf::loadView('area-soci.pdf.tessera', [
            'socio' => $socio,
            'tessera' => $tessera,
            'associazione' => $socio->associazione,
            'qrPng' => TesseraQrService::pngDataUri($tessera),
            'statoCalcolato' => $this->statoCalcolato($tessera),
        ])->setPaper('a5', 'landscape');

        return $pdf->download($filename);
    }

    public function wallet(Request $request, string $tesseraId, TesseraWallet $wallet): Response
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');
        /** @var Tessera $tessera */
        $tessera = $socio->tessere()->findOrFail($tesseraId);
        abort_unless(in_array($this->statoCalcolato($tessera), [Tessera::STATO_ATTIVA, 'In Scadenza'], true), 404);

        return response($wallet->passApple($tessera) ?? abort(404), 200, ['Content-Type' => 'application/vnd.apple.pkpass', 'Content-Disposition' => 'attachment; filename="tessera.pkpass"']);
    }

    /**
     * Nome del download (convenzione legacy): tessera_{numero_socio}_{anno}.pdf.
     * Il nome file è ricostruito SOLO da caratteri whitelistati ([A-Za-z0-9_-])
     * e dall'anno castato a intero: nessun input utente raggiunge il path e
     * basename() esclude per costruzione qualsiasi attraversamento di directory.
     */
    private function nomeFilePdf(Socio $socio, Tessera $tessera): string
    {
        $numeroSocio = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $socio->numero_socio);

        return basename(sprintf('tessera_%s_%d.pdf', $numeroSocio, (int) $tessera->anno_validita));
    }

    /**
     * Chiave di lookup del PDF pre-generato in storage privato, con il tenant
     * nel nome: tessera_{associazione_id}_{numero_socio}_{anno}.pdf (stessa
     * whitelist di caratteri di nomeFilePdf).
     */
    private function nomeFileArchivio(Socio $socio, Tessera $tessera): string
    {
        $tenant = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $socio->associazione_id);
        $numeroSocio = (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $socio->numero_socio);

        return basename(sprintf('tessera_%s_%s_%d.pdf', $tenant, $numeroSocio, (int) $tessera->anno_validita));
    }

    /**
     * Stato visualizzato nel portale (spec 8.8): se lo stato DB non è 'Attiva'
     * vale quello; altrimenti è derivato da data_scadenza (finestra 30gg).
     */
    private function statoCalcolato(Tessera $tessera): string
    {
        if ($tessera->stato !== Tessera::STATO_ATTIVA) {
            return (string) $tessera->stato;
        }

        $oggi = OraItaliana::oggi();

        if ($tessera->data_scadenza->lt($oggi)) {
            return Tessera::STATO_SCADUTA;
        }

        if ($tessera->data_scadenza->lte($oggi->copy()->addDays(30))) {
            return 'In Scadenza';
        }

        return Tessera::STATO_ATTIVA;
    }
}
