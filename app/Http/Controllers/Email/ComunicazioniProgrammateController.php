<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Comunicazione\NewsletterController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Comunicazione\NewsletterRequest;
use App\Http\Requests\Email\StoreComunicazioneRequest;
use App\Models\ComunicazioneProgrammata;
use App\Policies\ComunicazioneProgrammataPolicy;
use App\Services\Email\EmailHtmlSanitizer;
use App\Services\Email\InvioComunicazioni;
use App\Support\PerimetroSedi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Elenco delle comunicazioni e delle newsletter programmate: modifica, annullo, invio immediato. */
class ComunicazioniProgrammateController extends Controller
{
    private const TROPPO_TARDI = 'Questo invio è già partito o è stato annullato.';

    public function __construct(private readonly InvioComunicazioni $invio) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ComunicazioneProgrammata::class);

        return view('email.programmate', [
            'programmate' => ComunicazioneProgrammata::query()
                ->with('autore')
                ->whereIn('tipo', ComunicazioneProgrammataPolicy::tipiVisibili($request->user()))
                ->when(PerimetroSedi::limitato(), fn ($q) => $q->where('creata_da', $request->user()->id))
                ->orderByRaw("CASE stato WHEN 'non_inviata' THEN 0 WHEN 'programmata' THEN 1 ELSE 2 END")
                ->orderByRaw("CASE WHEN stato = 'programmata' THEN invia_dal END")
                ->orderByDesc('invia_dal')
                ->paginate(20),
        ]);
    }

    public function edit(ComunicazioneProgrammata $programmata): View|RedirectResponse
    {
        Gate::authorize('update', $programmata);

        if (! $programmata->isAperta()) {
            return redirect()->route('programmate.index')->with('warning', self::TROPPO_TARDI);
        }

        return $programmata->isNewsletter()
            ? app(NewsletterController::class)->index($programmata)
            : app(ComunicazioniController::class)->index($programmata);
    }

    public function update(ComunicazioneProgrammata $programmata, EmailHtmlSanitizer $sanitizer): RedirectResponse
    {
        Gate::authorize('update', $programmata);

        $fatto = $this->invio->modifica($programmata, $programmata->isNewsletter()
            ? app(NewsletterRequest::class)->perProgrammare()
            : app(StoreComunicazioneRequest::class)->perProgrammare($sanitizer));

        return $this->esito($fatto, 'Invio programmato aggiornato.');
    }

    public function annulla(ComunicazioneProgrammata $programmata): RedirectResponse
    {
        Gate::authorize('update', $programmata);

        return $this->esito($this->invio->annulla($programmata), 'Invio annullato: non partirà nessuna email.');
    }

    public function invia(ComunicazioneProgrammata $programmata): RedirectResponse
    {
        Gate::authorize('update', $programmata);

        $riga = $this->invio->invia($programmata, subito: true);
        if ($riga?->motivo !== null) {
            return redirect()->route('programmate.index')->with('danger', 'Non inviata. '.$riga->motivo);
        }

        return $this->esito($riga !== null, ($riga->destinatari ?? 0).' email in coda di invio.');
    }

    private function esito(bool $fatto, string $messaggio): RedirectResponse
    {
        return redirect()->route('programmate.index')->with($fatto ? 'success' : 'warning', $fatto ? $messaggio : self::TROPPO_TARDI);
    }
}
