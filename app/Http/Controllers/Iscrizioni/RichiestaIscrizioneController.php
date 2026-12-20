<?php

namespace App\Http\Controllers\Iscrizioni;

use App\Http\Controllers\Controller;
use App\Http\Requests\Iscrizioni\ApprovaRichiestaIscrizioneRequest;
use App\Http\Requests\Iscrizioni\RifiutaRichiestaIscrizioneRequest;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\RichiestaIscrizione;
use App\Models\Utente;
use App\Services\Iscrizioni\AllegatiIscrizione;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Iscrizioni\IscrizioneException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pagina admin "Richieste iscrizione" (PIANO-ISCRIZIONI §Admin):
 * richieste pendenti del form pubblico /a/{slug}/iscriviti con i dati
 * inviati espandibili, azioni APPROVA (socio → Attivo, account collegato,
 * tessera opzionale) / RIFIUTA (motivo obbligatorio, socio preiscritto
 * eliminato) e storico delle richieste già gestite.
 *
 * Firma e certificato del modulo (issue #104): serviti dal disco privato
 * solo a chi può vedere la richiesta; il certificato delle iscrizioni
 * dirette si registra tra i documenti del socio dallo storico.
 *
 * Autorizzazione: RichiestaIscrizionePolicy (soci.view / soci.update).
 * Una richiesta di un altro tenant produce 404 (global scope sul binding).
 */
class RichiestaIscrizioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly ApprovazioneIscrizioneService $approvazioni) {}

    public function index(): View
    {
        $this->authorize('viewAny', RichiestaIscrizione::class);

        $pendenti = RichiestaIscrizione::query()
            ->inAttesa()
            ->with(['account' => fn ($q) => $q->withTrashed(), 'socio', 'certificatoDocumento'])
            ->orderBy('created_at')
            ->get();

        $storico = RichiestaIscrizione::query()
            ->whereIn('stato', [RichiestaIscrizione::STATO_APPROVATA, RichiestaIscrizione::STATO_RIFIUTATA])
            ->with(['account' => fn ($q) => $q->withTrashed(), 'socio', 'gestore', 'certificatoDocumento'])
            ->orderByDesc('gestita_at')
            ->paginate(25, ['*'], 'storico');

        return view('iscrizioni.richieste', [
            'pendenti' => $pendenti,
            'storico' => $storico,
            // Nomi dei campi personalizzati per rendere leggibile dati_form
            'nomiCampi' => CampoPersonalizzato::query()->pluck('nome_campo', 'id'),
            // Anno della quota di ammissione (con la stagione sportiva, "2026/2027")
            'etichettaAnnoTesseramento' => Associazione::query()->find(RichiestaIscrizione::currentAssociazioneId())?->tesseramento()->etichettaAnnoCorrente()
                ?? (string) now()->year,
        ]);
    }

    public function approva(ApprovaRichiestaIscrizioneRequest $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->approvazioni->approva(
                $richiesta,
                $utente,
                $request->boolean('genera_tessera'),
                $request->validated('delibera_numero'),
                $request->validated('delibera_data'),
                $request->boolean('genera_quota', true),
            );
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', 'Richiesta approvata: il socio è ora attivo e collegato all\'account.'
                .($request->boolean('genera_tessera') ? ' Tessera generata.' : '')
                .($request->boolean('genera_quota', true) ? ' Quota associativa dell\'anno creata (se configurata).' : ''));
    }

    public function rifiuta(RifiutaRichiestaIscrizioneRequest $request, RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->approvazioni->rifiuta($richiesta, $utente, (string) $request->validated('motivo'));
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', 'Richiesta rifiutata: il richiedente riceverà il motivo via email.');
    }

    /**
     * Immagine della firma tracciata nel modulo, mostrata nella pagina.
     */
    public function firma(RichiestaIscrizione $richiesta): StreamedResponse
    {
        $this->authorize('view', $richiesta);

        $percorso = $richiesta->firma_percorso;
        $disco = Storage::disk(AllegatiIscrizione::DISCO);
        abort_unless(filled($percorso) && $disco->exists($percorso), 404);

        return $disco->response($percorso, 'firma-'.$richiesta->id.'.png', [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Certificato medico caricato con la richiesta e non ancora registrato
     * tra i documenti del socio (dopo, si scarica dalla scheda del socio).
     */
    public function certificato(RichiestaIscrizione $richiesta): StreamedResponse
    {
        $this->authorize('view', $richiesta);

        $percorso = $richiesta->certificato_percorso;
        $disco = Storage::disk(AllegatiIscrizione::DISCO);
        abort_unless(filled($percorso) && $disco->exists($percorso), 404);

        return $disco->download($percorso, $richiesta->certificato_nome_file ?: basename($percorso), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Iscrizione diretta: la segreteria ha guardato il certificato e lo
     * registra tra i documenti del socio (vale da qui per il check-in).
     */
    public function registraCertificato(RichiestaIscrizione $richiesta): RedirectResponse
    {
        $this->authorize('gestisci', $richiesta);

        /** @var Utente $utente */
        $utente = request()->user();

        try {
            $this->approvazioni->registraCertificato($richiesta, $utente);
        } catch (IscrizioneException $e) {
            return redirect()
                ->route('richieste-iscrizione.index')
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('richieste-iscrizione.index')
            ->with('success', 'Certificato medico registrato tra i documenti del socio.');
    }
}
