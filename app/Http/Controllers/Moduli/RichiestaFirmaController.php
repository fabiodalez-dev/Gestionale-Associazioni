<?php

namespace App\Http\Controllers\Moduli;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RichiestaFirma;
use App\Services\Moduli\FirmaConCodice;
use App\Services\RegistroAttivita\Annota;
use App\Services\Soci\DestinatariSoci;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Documenti da far firmare ai soci con un codice.
 */
class RichiestaFirmaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly FirmaConCodice $firme) {}

    public function index(): View
    {
        $this->authorize('viewAny', RichiestaFirma::class);

        return view('documenti-verbali-scadenze.firme.index', [
            'richieste' => RichiestaFirma::query()->withCount(['firme', 'firme as firmate_count' => fn ($q) => $q->whereNotNull('firmato_il')])->orderByDesc('created_at')->paginate(25),
        ]);
    }

    public function store(Request $request, DestinatariSoci $destinatari): RedirectResponse
    {
        $this->authorize('create', RichiestaFirma::class);

        $dati = $request->validate([
            'titolo' => ['required', 'string', 'max:200'],
            'testo' => ['nullable', 'string', 'max:5000'],
            'scade_il' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.OraItaliana::oggi()->toDateString(), 'before:+1 year'],
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ], [], ['scade_il' => 'scadenza']);
        $soci = $destinatari->scelti($request);
        /** @var UploadedFile $file */
        $file = $request->file('file');

        $richiesta = DB::transaction(function () use ($dati, $file, $request): RichiestaFirma {
            $richiesta = RichiestaFirma::create(['impronta' => hash('sha256', (string) $file->get()), 'creata_da' => $request->user()?->getAuthIdentifier()] + collect($dati)->except('file')->all());
            $richiesta->addMedia($file)->toMediaCollection(RichiestaFirma::COLLEZIONE_ALLEGATI);

            return $richiesta;
        });

        return $this->invitati($richiesta, $soci->count(), $this->firme->invita($richiesta, $soci));
    }

    public function show(RichiestaFirma $richiesta): View
    {
        $this->authorize('view', $richiesta);

        return view('documenti-verbali-scadenze.firme.show', [
            'richiesta' => $richiesta,
            'firme' => $richiesta->firme()->with('socio')->orderByRaw('firmato_il is null')->orderBy('created_at')->paginate(50),
        ]);
    }

    public function invita(Request $request, RichiestaFirma $richiesta, DestinatariSoci $destinatari): RedirectResponse
    {
        $this->authorize('update', $richiesta);
        abort_if($richiesta->scaduta(), 404);
        $soci = $destinatari->scelti($request);

        return $this->invitati($richiesta, $soci->count(), $this->firme->invita($richiesta, $soci));
    }

    public function destroy(RichiestaFirma $richiesta): RedirectResponse
    {
        $this->authorize('delete', $richiesta);
        if ($richiesta->firme()->whereNotNull('firmato_il')->exists()) {
            return back()->with('error', 'Qualcuno ha già firmato: il documento e le prove della firma vanno conservati.');
        }
        $richiesta->delete();

        return redirect()->route('firme.index')->with('success', 'Richiesta eliminata.');
    }

    /** Il documento originale, com'è stato inviato. */
    public function download(RichiestaFirma $richiesta): Response
    {
        $this->authorize('view', $richiesta);

        return response($richiesta->contenuto() ?? abort(404), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="documento.pdf"']);
    }

    /** Elenco delle firme con impronta del documento, ora, canale e indirizzo IP. */
    public function pdf(RichiestaFirma $richiesta): Response
    {
        $this->authorize('view', $richiesta);

        $associazione = Associazione::query()->findOrFail($richiesta->associazione_id);

        Annota::esportazione($richiesta, 'Elenco delle firme', $richiesta->firme()->whereNotNull('firmato_il')->count());

        return Pdf::loadView('documenti-verbali-scadenze.firme.pdf', [
            'richiesta' => $richiesta,
            'firme' => $richiesta->firme()->with('socio')->whereNotNull('firmato_il')->orderBy('firmato_il')->get(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape')->download('firme.pdf');
    }

    private function invitati(RichiestaFirma $richiesta, int $scelti, int $invitati): RedirectResponse
    {
        Annota::invio($richiesta, 'Documento da firmare: '.$richiesta->titolo, $invitati);

        return redirect()->route('firme.show', $richiesta)->with('success', "Link inviato a $invitati soci.".($invitati < $scelti ? ' Gli altri '.($scelti - $invitati).' non hanno un\'email o lo avevano già ricevuto.' : ''));
    }
}
