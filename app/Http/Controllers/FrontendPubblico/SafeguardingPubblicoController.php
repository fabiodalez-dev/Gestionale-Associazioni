<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\DocumentoSafeguarding;
use App\Models\ResponsabileSafeguarding;
use App\Models\SegnalazioneSafeguarding;
use App\Notifications\Adempimenti\SegnalazioneRicevutaNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pagina safeguarding del mini-sito: responsabile, documenti e segnalazioni
 * riservate. Esiste solo per le ASD e SSD che ne hanno nominato uno: fra un
 * incarico e l'altro resta aperta per leggere le risposte già date.
 */
class SafeguardingPubblicoController extends Controller
{
    public function show(Associazione $associazione): View
    {
        $responsabile = $this->responsabile($associazione);

        return view('pubblico.safeguarding', [
            'associazione' => $associazione,
            'responsabile' => $responsabile,
            'documenti' => DocumentoSafeguarding::allTenants()->where('associazione_id', $associazione->id)->whereNotNull('pubblicato_il')->with('media')->orderBy('tipo')->get(),
            'segnalazione' => null,
        ]);
    }

    public function store(Request $request, Associazione $associazione): RedirectResponse
    {
        $responsabile = $this->responsabile($associazione);
        // Senza un utente collegato nessuno potrebbe leggerla
        abort_if($responsabile?->utente_id === null, 404);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'min:20', 'max:10000'],
            'contatto' => ['nullable', 'string', 'max:255'],
        ], [], ['testo' => 'segnalazione']);

        $codice = Str::upper(Str::password(16, symbols: false));
        SegnalazioneSafeguarding::create($dati + ['associazione_id' => $associazione->id, 'responsabile_id' => $responsabile->id, 'codice' => SegnalazioneSafeguarding::impronta($codice)]);
        $responsabile->utente?->notify(new SegnalazioneRicevutaNotification($associazione));

        return redirect()->route('pubblico.safeguarding.show', $associazione->slug)->with('codice', implode('-', str_split($codice, 4)));
    }

    /** Stato e risposta, con il codice ricevuto all'invio. */
    public function segui(Request $request, Associazione $associazione): View
    {
        $responsabile = $this->responsabile($associazione);
        $dati = $request->validate(['codice' => ['required', 'string', 'max:40']]);

        $segnalazione = SegnalazioneSafeguarding::allTenants()->where('associazione_id', $associazione->id)
            ->where('codice', SegnalazioneSafeguarding::impronta($dati['codice']))->first();

        return view('pubblico.safeguarding', [
            'associazione' => $associazione,
            'responsabile' => $responsabile,
            'documenti' => collect(),
            'segnalazione' => $segnalazione ?? false,
        ]);
    }

    public function documento(Associazione $associazione, string $documento, int $media): StreamedResponse
    {
        $this->responsabile($associazione);
        $allegato = DocumentoSafeguarding::allTenants()->where('associazione_id', $associazione->id)->whereNotNull('pubblicato_il')
            ->findOrFail($documento)->getMedia(DocumentoSafeguarding::COLLEZIONE_ALLEGATI)->firstWhere('id', $media);
        abort_if($allegato === null, 404);

        return response()->streamDownload(function () use ($allegato): void {
            $stream = $allegato->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($allegato), ['Content-Type' => $allegato->mime_type ?: 'application/octet-stream']);
    }

    private function responsabile(Associazione $associazione): ?ResponsabileSafeguarding
    {
        abort_unless($associazione->asd()->attiva && ResponsabileSafeguarding::allTenants()->where('associazione_id', $associazione->id)->exists(), 404);

        return ResponsabileSafeguarding::inCarica($associazione->id);
    }
}
