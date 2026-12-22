<?php

namespace App\Http\Controllers\Banca;

use App\Http\Controllers\Controller;
use App\Models\CategoriaMovimento;
use App\Models\RigaBanca;
use App\Models\Utente;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Banca\LetturaEstrattoConto;
use App\Services\Pagamenti\QuotaGiaPagataException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Estratto conto della banca: importazione del file e abbinamento delle
 * righe a movimenti, quote e fatture.
 */
class EstrattoBancaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly AbbinamentoBanca $abbinamento) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RigaBanca::class);

        $stato = $request->query('stato');
        $stato = is_string($stato) && isset(RigaBanca::STATI[$stato]) ? $stato : RigaBanca::STATO_NUOVA;
        $righe = RigaBanca::query()->with('movimento')->where('stato', $stato)->orderByDesc('data')->orderBy('id')->paginate(25)->withQueryString();
        $this->abbinamento->preparaCategorie((string) session('associazione_id'));

        return view('banca.index', [
            'righe' => $righe,
            'stato' => $stato,
            'conteggi' => RigaBanca::query()->toBase()->selectRaw('stato, count(*) as totale')->groupBy('stato')->pluck('totale', 'stato'),
            'proposte' => $stato === RigaBanca::STATO_NUOVA ? $this->abbinamento->proposte(collect($righe->items())) : [],
            'categorie' => CategoriaMovimento::query()->orderBy('nome')->get(['id', 'nome', 'tipo']),
        ]);
    }

    public function importa(Request $request, LetturaEstrattoConto $lettura): RedirectResponse
    {
        $this->authorize('create', RigaBanca::class);

        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:xml,csv,txt,xlsx,xls']]);
        $file = $request->file('file');

        try {
            $esito = $this->abbinamento->importa($lettura->leggi((string) $file->getRealPath(), $file->getClientOriginalExtension()), $file->getClientOriginalName());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return redirect()->route('banca.index')->with('success', $esito['nuove'].' righe importate'.($esito['doppie'] > 0 ? ', '.$esito['doppie'].' già presenti' : '').'.');
    }

    public function abbina(Request $request, RigaBanca $riga): RedirectResponse
    {
        $this->authorize('update', $riga);

        $dati = $request->validate(['proposta' => ['required', 'string', 'regex:/^(movimento|quota|emessa|ricevuta):[a-f0-9\-]{36}$/']]);
        try {
            $this->abbinamento->abbina($riga, $dati['proposta'], $this->utente($request));
        } catch (QuotaGiaPagataException) {
            throw ValidationException::withMessages(['riga' => 'La quota risulta già pagata.']);
        }

        return back()->with('success', 'Riga abbinata.');
    }

    /** Abbina in una volta le righe con una sola proposta sicura. */
    public function abbinaSicure(Request $request): RedirectResponse
    {
        $this->authorize('create', RigaBanca::class);

        $righe = RigaBanca::query()->where('stato', RigaBanca::STATO_NUOVA)->orderBy('data')->limit(100)->get();
        $abbinate = 0;
        $usate = [];
        foreach ($this->abbinamento->proposte($righe) as $id => $proposte) {
            $sicura = collect($proposte)->firstWhere('sicura', true);
            $riga = $righe->firstWhere('id', $id);
            if ($sicura === null || $riga === null || isset($usate[$sicura['valore']])) {
                continue;
            }
            $usate[$sicura['valore']] = true;
            try {
                $this->abbinamento->abbina($riga, $sicura['valore'], $this->utente($request));
                $abbinate++;
            } catch (ValidationException|AuthorizationException|QuotaGiaPagataException) {
                // La riga resta da abbinare a mano
            }
        }

        return redirect()->route('banca.index')->with('success', $abbinate === 0 ? 'Nessun abbinamento sicuro: scegli tu riga per riga.' : $abbinate.' righe abbinate.');
    }

    public function movimento(Request $request, RigaBanca $riga): RedirectResponse
    {
        $this->authorize('update', $riga);

        $dati = $request->validate([
            'categoria_id' => ['nullable', 'uuid', Rule::exists('categorie_movimento', 'id')->where('associazione_id', $riga->associazione_id)->where('tipo', (float) $riga->importo > 0 ? 'entrata' : 'uscita')],
            'descrizione' => ['required', 'string', 'max:500'],
        ]);
        $this->abbinamento->creaMovimento($riga, $dati['categoria_id'] ?? null, $dati['descrizione'], $this->utente($request));

        return back()->with('success', 'Movimento registrato in prima nota.');
    }

    public function ignora(RigaBanca $riga): RedirectResponse
    {
        $this->authorize('update', $riga);

        RigaBanca::query()->whereKey($riga->id)->where('stato', RigaBanca::STATO_NUOVA)->update(['stato' => RigaBanca::STATO_IGNORATA]);

        return back()->with('success', 'Riga messa da parte.');
    }

    /** Scioglie l'abbinamento: pagamenti e movimenti registrati restano. */
    public function riapri(RigaBanca $riga): RedirectResponse
    {
        $this->authorize('update', $riga);

        $riga->update(['stato' => RigaBanca::STATO_NUOVA, 'movimento_id' => null]);

        return back()->with('success', 'Riga di nuovo da abbinare. I movimenti di prima nota non sono cambiati.');
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }
}
