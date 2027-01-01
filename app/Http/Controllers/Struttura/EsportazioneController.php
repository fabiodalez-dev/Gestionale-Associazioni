<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Esportazione;
use App\Models\Utente;
use App\Services\Esportazione\EsportaAssociazione;
use App\Services\Esportazione\MappaDati;
use App\Services\Sistema\CronDiRiserva;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Archivio completo dell'associazione. Password e codice si chiedono ogni volta. */
class EsportazioneController extends Controller
{
    use AuthorizesRequests;
    use ConfermaIdentita;

    public function __construct(private readonly EsportaAssociazione $servizio) {}

    public function index(Request $request, MappaDati $mappa): View
    {
        $this->authorize('esportaTutto', $this->associazione());
        $utente = $this->utente($request);

        return view('struttura.esportazione.index', [
            'esportazioni' => Esportazione::query()->where('tipo', Esportazione::COMPLETA)->latest()->limit(20)->get(),
            'utente' => $utente,
            'omesse' => $mappa->omesse($utente),
        ]);
    }

    public function store(Request $request, CronDiRiserva $cron): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('esportaTutto', $associazione);
        // La coda degli archivi la elabora solo il cron vero: senza, resterebbe ferma e bloccherebbe le altre richieste
        if ($cron->necessario()) {
            return redirect()->route('esportazione.index')->with('error', 'Per preparare l\'archivio serve il cron, che non risulta attivo. Configuralo e riprova.');
        }
        $utente = $this->utente($request);
        $this->confermaIdentita($request, $utente);

        $esportazione = $this->servizio->avvia($associazione, $utente);
        activity('accessi')->causedBy($utente)->performedOn($esportazione)->event('esportazione')->withProperties(['associazione_id' => $associazione->id])->log('Archivio completo dei dati richiesto');
        $this->servizio->avvisa($associazione, $utente, Utente::query()->where('associazione_id', $associazione->id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->whereKeyNot($utente->id)->get());

        return redirect()->route('esportazione.index')->with('success', 'Archivio in preparazione: ti scriviamo quando è pronto.');
    }

    public function scarica(Request $request, Esportazione $esportazione, MappaDati $mappa): BinaryFileResponse
    {
        $associazione = $this->associazione();
        $this->authorize('esportaTutto', $associazione);
        $utente = $this->utente($request);
        // Solo chi l'ha chiesto: il contenuto dipende dai suoi permessi
        abort_unless($esportazione->tipo === Esportazione::COMPLETA && $esportazione->utente_id === $utente->id && $esportazione->scaricabile(), 404);
        // I permessi possono essere cambiati da quando l'ha chiesto
        abort_if(array_diff($mappa->omesse($utente), $esportazione->avanzamento['omesse'] ?? []) !== [], 403);
        $this->confermaIdentita($request, $utente);

        $numero = (int) $request->input('parte', 1);
        $parti = $esportazione->parti ?? [];
        abort_unless(isset($parti[$numero - 1]), 404);
        activity('accessi')->causedBy($utente)->performedOn($esportazione)->event('scaricato')->withProperties(['associazione_id' => $associazione->id, 'parte' => $numero])->log('Archivio completo dei dati scaricato');

        return response()->download(
            Storage::disk('local')->path($esportazione->cartella().'/'.$parti[$numero - 1]['nome']),
            str($associazione->nome)->slug()->limit(60, '').'-'.OraItaliana::di($esportazione->created_at)?->format('Y-m-d').'-'.$numero.'-di-'.count($parti).'.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
