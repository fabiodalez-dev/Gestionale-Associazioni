<?php

namespace App\Http\Controllers\Banca;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Economia\DonazioneAdminController;
use App\Models\CategoriaMovimento;
use App\Models\Conto;
use App\Models\Donazione;
use App\Models\RaccoltaFondi;
use App\Models\RigaBanca;
use App\Models\Utente;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Banca\LetturaEstrattoConto;
use App\Services\Pagamenti\QuotaGiaPagataException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Estratto conto della banca: importazione del file e abbinamento delle
 * righe a movimenti, quote, fatture, rimborsi.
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
        $righe = RigaBanca::query()->with(['movimento', 'conto', 'distinta', 'pagamentoCumulativo', 'distintaBonifici'])->where('stato', $stato)->orderByDesc('data')->orderBy('id')->paginate(25)->withQueryString();
        $this->abbinamento->preparaCategorie((string) session('associazione_id'));

        return view('banca.index', [
            'righe' => $righe,
            'stato' => $stato,
            'conti' => Conto::query()->where('attivo', true)->where('tipo', '!=', Conto::CASSA)->orderBy('nome')->get(),
            'conteggi' => RigaBanca::query()->toBase()->selectRaw('stato, count(*) as totale')->groupBy('stato')->pluck('totale', 'stato'),
            'proposte' => $stato === RigaBanca::STATO_NUOVA ? $this->abbinamento->proposte(collect($righe->items())) : [],
            'donatori' => $stato === RigaBanca::STATO_NUOVA && Gate::allows('create', Donazione::class) ? $this->abbinamento->donatori(collect($righe->items())) : [],
            'raccolte' => RaccoltaFondi::query()->orderByDesc('al')->limit(50)->get(['id', 'nome']),
            'categorie' => CategoriaMovimento::query()->orderBy('nome')->get(['id', 'nome', 'tipo']),
        ]);
    }

    public function importa(Request $request, LetturaEstrattoConto $lettura): RedirectResponse
    {
        $this->authorize('create', RigaBanca::class);

        $dati = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'extensions:xml,csv,txt,xlsx,xls'],
            'conto_id' => ['nullable', 'uuid'],
        ]);
        $conto = filled($dati['conto_id'] ?? null) ? Conto::query()->where('tipo', '!=', Conto::CASSA)->findOrFail($dati['conto_id']) : null;
        $file = $request->file('file');

        try {
            $esito = $this->abbinamento->importa($lettura->leggi((string) $file->getRealPath(), $file->getClientOriginalExtension()), $file->getClientOriginalName(), $this->utente($request), $conto);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $risposta = redirect()->route('banca.index')->with('success', $esito['nuove'].' righe importate'.($esito['doppie'] > 0 ? ', '.$esito['doppie'].' già presenti' : '').'.');

        return $esito['spostati'] === 0 ? $risposta : $risposta->with('warning', 'Alcune righe erano già abbinate ma senza conto: '
            .($esito['spostati'] === 1 ? 'un movimento di prima nota è passato' : $esito['spostati'].' movimenti di prima nota sono passati').' sul conto dell\'estratto. Se il conto non è quello giusto, correggili in prima nota.');
    }

    public function abbina(Request $request, RigaBanca $riga): RedirectResponse
    {
        $this->authorize('update', $riga);

        $dati = $request->validate(['proposta' => ['required', 'string', 'regex:/^(movimento|ricorrente|distinta|cumulativo|quota|emessa|ricevuta|bonifici|rimborso):[a-f0-9\-]{36}$/']]);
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

        $abbinate = $this->abbinamento->abbinaSicure($this->utente($request));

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

    /** Un bonifico spontaneo è una donazione: entra nei riepiloghi e nel file per il 730. */
    public function donazione(Request $request, RigaBanca $riga): RedirectResponse
    {
        $this->authorize('update', $riga);
        $this->authorize('create', Donazione::class);

        [$regole, $messaggi, $nomi] = DonazioneAdminController::regoleDonatore($request);
        $dati = $request->validate($regole + DonazioneAdminController::regolaRaccolta($riga->associazione_id), $messaggi, $nomi + ['raccolta_id' => 'raccolta fondi']);
        $this->abbinamento->creaDonazione($riga, $dati, $request->boolean('ricevuta'));

        return back()->with('success', 'Donazione registrata, anche in prima nota.');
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

        $riga->update(['stato' => RigaBanca::STATO_NUOVA, 'movimento_id' => null, 'distinta_id' => null, 'pagamento_cumulativo_id' => null, 'distinta_bonifici_id' => null]);

        return back()->with('success', 'Riga di nuovo da abbinare. I movimenti di prima nota non sono cambiati.');
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }
}
