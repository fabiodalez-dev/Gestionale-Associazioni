<?php

namespace App\Http\Controllers\Segreteria;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use App\Services\Segreteria\RichiesteSegreteria;
use App\Settings\SegreteriaSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Richieste dei soci alla segreteria: elenco, risposta, incaricato e chiusura. */
class RichiestaSegreteriaController extends Controller
{
    use AuthorizesRequests;

    /** Un messaggio, da una parte o dall'altra: testo e al massimo un file. */
    public const MESSAGGIO = [
        'testo' => ['required', 'string', 'max:5000'],
        'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,odt', 'max:10240'],
    ];

    private const FILTRI = ['aperte', 'mie', 'da_rispondere', RichiestaSegreteria::CHIUSA];

    public function __construct(private readonly RichiesteSegreteria $richieste) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RichiestaSegreteria::class);
        $filtro = in_array($request->query('filtro'), self::FILTRI, true) ? $request->query('filtro') : 'aperte';
        $argomento = array_key_exists((string) $request->query('argomento'), RichiestaSegreteria::ARGOMENTI) ? (string) $request->query('argomento') : null;

        return view('segreteria.index', [
            // Prima quelle che aspettano una risposta, dalla più vecchia
            'richieste' => RichiestaSegreteria::query()->with(['incaricato'])
                ->when($filtro === RichiestaSegreteria::CHIUSA, fn ($q) => $q->where('stato', RichiestaSegreteria::CHIUSA), fn ($q) => $q->where('stato', '!=', RichiestaSegreteria::CHIUSA))
                ->when($filtro === 'mie', fn ($q) => $q->where('assegnata_a', $request->user()?->getKey()))
                ->when($filtro === 'da_rispondere', fn ($q) => $q->where('da_rispondere', true))
                ->when($argomento !== null, fn ($q) => $q->where('argomento', $argomento))
                ->orderByDesc('da_rispondere')->orderBy('ultimo_messaggio_il', $filtro === RichiestaSegreteria::CHIUSA ? 'desc' : 'asc')
                ->paginate(30)->withQueryString(),
            'filtro' => $filtro,
            'argomento' => $argomento,
            'impostazioni' => $this->associazione($request)->impostazioni(SegreteriaSettings::class),
        ]);
    }

    public function show(RichiestaSegreteria $richiesta): View
    {
        $this->authorize('view', $richiesta);

        return view('segreteria.show', [
            'richiesta' => $richiesta->load(['socio' => fn ($q) => $q->withTrashed(), 'messaggi.media', 'incaricato']),
            'incaricabili' => $richiesta->incaricabili('segreteria.update'),
        ]);
    }

    public function rispondi(Request $request, RichiestaSegreteria $richiesta): RedirectResponse
    {
        $this->authorize('update', $richiesta);
        $dati = $request->validate(self::MESSAGGIO + ['chiudi' => ['boolean']], [], ['testo' => 'risposta', 'file' => 'allegato']);
        $avvisato = $this->richieste->rispondi($richiesta, $request->user(), $dati['testo'], $request->file('file'), $request->boolean('chiudi'));

        return redirect()->route('segreteria.show', $richiesta)->with('success', $avvisato
            ? 'Risposta inviata: arriva anche per email.'
            : 'Risposta salvata. Manca un indirizzo email che funziona: avvisa tu chi ha scritto.');
    }

    public function update(Request $request, RichiestaSegreteria $richiesta): RedirectResponse
    {
        $this->authorize('update', $richiesta);
        $incaricabili = $richiesta->incaricabili('segreteria.update');
        $dati = $request->validate([
            'assegnata_a' => ['sometimes', 'nullable', Rule::in($incaricabili->pluck('id')->all())],
            'chiusa' => ['sometimes', 'boolean'],
        ], ['assegnata_a.in' => 'Questa persona non può occuparsene.'], ['assegnata_a' => 'incaricato']);

        if (array_key_exists('assegnata_a', $dati)) {
            $this->richieste->assegna($richiesta, $incaricabili->firstWhere('id', $dati['assegnata_a']), $request->user());
        }
        if (array_key_exists('chiusa', $dati)) {
            $this->richieste->chiudi($richiesta, $request->boolean('chiusa'));
        }

        return redirect()->route('segreteria.show', $richiesta)->with('success', 'Richiesta aggiornata.');
    }

    public function destroy(RichiestaSegreteria $richiesta): RedirectResponse
    {
        $this->authorize('delete', $richiesta);
        $richiesta->delete();

        return redirect()->route('segreteria.index')->with('success', 'Richiesta eliminata.');
    }

    public function file(RichiestaSegreteria $richiesta, string $messaggio): StreamedResponse
    {
        $this->authorize('view', $richiesta);

        return self::scarica($richiesta->messaggi()->findOrFail($messaggio));
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $this->authorize('impostazioni', RichiestaSegreteria::class);
        $dati = $request->validate(['attiva' => ['boolean'], 'istruzioni' => ['nullable', 'string', 'max:2000']]);
        $this->associazione($request)->impostazioni(SegreteriaSettings::class)
            ->aggiorna(['attiva' => $request->boolean('attiva'), 'istruzioni' => $dati['istruzioni'] ?? null]);

        return redirect()->route('segreteria.index')->with('success', 'Impostazioni salvate.');
    }

    /** Sempre come download: è un file scelto da un'altra persona. */
    public static function scarica(MessaggioSegreteria $messaggio): StreamedResponse
    {
        $allegato = $messaggio->allegato() ?? abort(404);

        return response()->streamDownload(function () use ($allegato): void {
            $stream = $allegato->stream();
            fpassthru($stream);
            fclose($stream);
        }, AllegatiController::nomeAllegato($allegato), ['Content-Type' => $allegato->mime_type ?: 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}
