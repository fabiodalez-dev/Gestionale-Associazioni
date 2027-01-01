<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\DocumentoSafeguarding;
use App\Models\ResponsabileSafeguarding;
use App\Models\SegnalazioneSafeguarding;
use App\Models\Utente;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Responsabile safeguarding e documenti. Le segnalazioni sono a parte, visibili
 * solo al responsabile.
 */
class SafeguardingController extends Controller
{
    use AuthorizesRequests;

    /** Validità delle linee guida federali e del modello (art. 16 D.Lgs. 39/2021). */
    private const ANNI_REVISIONE = 4;

    public function index(): View
    {
        $this->authorize('viewAny', ResponsabileSafeguarding::class);

        $associazione = $this->associazione();
        $responsabile = ResponsabileSafeguarding::inCarica($associazione->id);
        $documenti = DocumentoSafeguarding::query()->withCount('media')->orderByDesc('adottato_il')->get();
        $mancanze = [];
        if ($responsabile === null) {
            $mancanze[] = 'Nessun responsabile in carica.';
        } else {
            if (! $responsabile->casellarioValido()) {
                $mancanze[] = 'Manca il certificato del casellario del responsabile, o alla nomina aveva più di sei mesi.';
            }
            if ($responsabile->comunicato_il === null) {
                $mancanze[] = "Nomina non ancora comunicata all'ente di affiliazione.";
            }
            if ($responsabile->utente_id === null) {
                $mancanze[] = 'Il responsabile non ha un utente collegato: nessuno può leggere le segnalazioni, quindi il modulo sul sito è spento.';
            }
        }
        foreach (DocumentoSafeguarding::TIPI as $tipo => $nome) {
            if (! $documenti->contains('tipo', $tipo)) {
                $mancanze[] = $nome.': non ancora registrato.';
            }
        }

        return view('adempimenti.safeguarding', [
            'associazione' => $associazione,
            'responsabile' => $responsabile,
            'responsabili' => ResponsabileSafeguarding::query()->orderByDesc('nominato_il')->get(),
            'documenti' => $documenti,
            'mancanze' => $mancanze,
            'utenti' => Utente::query()->where('associazione_id', $associazione->id)->orderBy('cognome')->get(),
        ]);
    }

    public function nomina(Request $request): RedirectResponse
    {
        $this->authorize('create', ResponsabileSafeguarding::class);

        $dati = $this->validaResponsabile($request);
        // Uno solo in carica: la nuova nomina chiude la precedente
        ResponsabileSafeguarding::query()->whereNull('cessato_il')->get()->each->update(['cessato_il' => $dati['nominato_il']]);
        ResponsabileSafeguarding::create($dati);

        return redirect()->route('safeguarding.index')->with('success', "Nomina registrata. Comunicala all'ente di affiliazione.");
    }

    public function aggiorna(Request $request, ResponsabileSafeguarding $responsabile): RedirectResponse
    {
        $this->authorize('update', $responsabile);

        $dati = $this->validaResponsabile($request);
        // Cambiare utente darebbe a un altro le segnalazioni già ricevute: serve una
        // nuova nomina, anche se l'utente di prima è stato eliminato
        if ($responsabile->utente_id !== null || $responsabile->segnalazioni()->exists()) {
            unset($dati['utente_id']);
        }
        $responsabile->update($dati);

        return redirect()->route('safeguarding.index')->with('success', 'Dati del responsabile salvati.');
    }

    public function documento(Request $request): RedirectResponse
    {
        $this->authorize('create', DocumentoSafeguarding::class);

        $dati = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(DocumentoSafeguarding::TIPI))],
            'adottato_il' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'pubblicato_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], [], ['adottato_il' => 'data di adozione', 'pubblicato_il' => 'data di pubblicazione']);
        $documento = DocumentoSafeguarding::create($dati + ['rivedere_entro' => Carbon::parse($dati['adottato_il'])->addYears(self::ANNI_REVISIONE)]);

        return redirect()->route('allegati.index', ['safeguarding', $documento])->with('success', 'Documento registrato: carica qui il file.');
    }

    public function pubblica(DocumentoSafeguarding $documento): RedirectResponse
    {
        $this->authorize('update', $documento);

        $documento->update(['pubblicato_il' => $documento->pubblicato_il === null ? OraItaliana::giorno() : null]);

        return redirect()->route('safeguarding.index')->with('success', $documento->pubblicato_il === null ? 'Documento tolto dal sito.' : 'Documento pubblicato sul sito.');
    }

    public function eliminaDocumento(DocumentoSafeguarding $documento): RedirectResponse
    {
        $this->authorize('delete', $documento);

        $documento->delete();

        return redirect()->route('safeguarding.index')->with('success', 'Documento eliminato.');
    }

    public function segnalazioni(Request $request): View
    {
        $this->authorize('viewAny', SegnalazioneSafeguarding::class);

        return view('adempimenti.segnalazioni', [
            'successore' => $this->successore($request),
            'segnalazioni' => SegnalazioneSafeguarding::query()
                ->whereHas('responsabile', fn ($q) => $q->where('utente_id', $request->user()?->getAuthIdentifier()))
                ->orderByRaw('chiusa_il is not null')->orderByDesc('created_at')->paginate(20),
        ]);
    }

    public function rispondi(Request $request, SegnalazioneSafeguarding $segnalazione): RedirectResponse
    {
        $this->authorize('update', $segnalazione);

        $dati = $request->validate([
            'stato' => ['required', Rule::in(array_keys(SegnalazioneSafeguarding::STATI))],
            'risposta' => ['nullable', 'string', 'max:10000'],
            'note' => ['nullable', 'string', 'max:10000'],
        ]);
        $segnalazione->update($dati + ['chiusa_il' => $dati['stato'] === 'chiusa' ? ($segnalazione->chiusa_il ?? now()) : null]);

        return redirect()->route('safeguarding.segnalazioni')->with('success', 'Segnalazione aggiornata.');
    }

    /** Consegna al nuovo responsabile, decisa da chi ha ricevuto la segnalazione. */
    public function passa(Request $request, SegnalazioneSafeguarding $segnalazione): RedirectResponse
    {
        $this->authorize('update', $segnalazione);
        $successore = $this->successore($request);
        abort_if($successore === null, 404);
        // Tra la pagina e il clic la nomina può cambiare: passa solo a chi era indicato
        abort_unless($request->input('utente_id') === $successore->utente_id && $request->input('responsabile_id') === $successore->id, 409);

        $segnalazione->update(['responsabile_id' => $successore->id]);

        return redirect()->route('safeguarding.segnalazioni')->with('success', 'Segnalazione passata a '.$successore->utente?->nome_completo.'.');
    }

    /** Responsabile in carica, se non è chi sta guardando. */
    private function successore(Request $request): ?ResponsabileSafeguarding
    {
        $inCarica = ResponsabileSafeguarding::inCarica((string) session('associazione_id'));

        return $inCarica?->utente_id !== null && $inCarica->utente_id !== $request->user()?->getAuthIdentifier() ? $inCarica : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function validaResponsabile(Request $request): array
    {
        return $request->validate([
            'utente_id' => ['nullable', Rule::exists('utenti', 'id')->where('associazione_id', (string) session('associazione_id'))],
            'nome' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'nominato_il' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'cessato_il' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:nominato_il'],
            'casellario_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'comunicato_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], [], ['utente_id' => 'utente', 'nominato_il' => 'data di nomina', 'cessato_il' => 'fine incarico', 'casellario_il' => 'data del certificato', 'comunicato_il' => 'data della comunicazione']);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
