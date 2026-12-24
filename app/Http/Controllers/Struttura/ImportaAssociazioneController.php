<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Esportazione\ImportaAssociazione;
use App\Services\Sistema\CronDiRiserva;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;

/** Super admin: riporta qui un'associazione da un archivio completo. */
class ImportaAssociazioneController extends Controller
{
    use AuthorizesRequests;
    use ConfermaIdentita;

    public function __construct(private readonly ImportaAssociazione $servizio) {}

    public function index(): View
    {
        $this->authorize('create', Associazione::class);
        $stato = $this->servizio->stato();

        return view('struttura.associazioni.importa', [
            'stato' => $stato,
            'esame' => $stato === null ? $this->servizio->esamina() : null,
        ]);
    }

    public function carica(Request $request): RedirectResponse
    {
        $this->authorize('create', Associazione::class);
        abort_if($this->servizio->stato() !== null, 409, 'C\'è già un\'importazione: chiudila prima.');
        $request->validate(['parti' => ['required', 'array', 'max:20'], 'parti.*' => ['file', 'extensions:zip', 'mimetypes:application/zip,application/x-zip-compressed,application/octet-stream']], [], ['parti' => 'archivio', 'parti.*' => 'archivio']);
        /** @var list<UploadedFile> $file */
        $file = array_values($request->file('parti', []));
        $this->servizio->carica($file);

        return redirect()->route('associazioni.importa')->with('success', 'Archivio caricato: controlla e conferma.');
    }

    public function avvia(Request $request, CronDiRiserva $cron): RedirectResponse
    {
        $this->authorize('create', Associazione::class);
        // La coda degli archivi la elabora solo il cron vero: senza, l'importazione non partirebbe mai
        if ($cron->necessario()) {
            return redirect()->route('associazioni.importa')->with('error', 'Per importare serve il cron, che non risulta attivo. Configuralo e riprova.');
        }
        /** @var Utente $utente */
        $utente = $request->user();
        $this->confermaIdentita($request, $utente);
        $this->servizio->avvia();
        activity('accessi')->causedBy($utente)->event('importazione')->log('Importazione di un\'associazione avviata');

        return redirect()->route('associazioni.importa');
    }

    public function annulla(): RedirectResponse
    {
        $this->authorize('create', Associazione::class);
        abort_if(in_array($this->servizio->stato()['fase'] ?? '', ['in_coda', 'dati', 'file'], true), 409, 'L\'importazione è in corso.');
        $this->servizio->annulla();

        return redirect()->route('associazioni.index')->with('success', 'Cartella dell\'importazione svuotata.');
    }
}
