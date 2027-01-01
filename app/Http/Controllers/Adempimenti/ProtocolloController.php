<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\AllegatiController;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\RispostaModulo;
use App\Services\Adempimenti\LetturaEmail;
use App\Services\Registro\RegistriArchiviati;
use App\Services\RegistroAttivita\Annota;
use App\Services\Struttura\LogoAssociazione;
use App\Settings\ProtocolloSettings;
use App\Support\Media\CaricaAllegato;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Protocollo della corrispondenza in entrata e in uscita.
 */
class ProtocolloController extends Controller
{
    use AuthorizesRequests;

    private const SEGNALAZIONE_NON_VALIDA = 'La segnalazione non c\'è più, è già in protocollo o non la puoi gestire.';

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RegistrazioneProtocollo::class);

        $anno = $this->anno($request);
        $cerca = trim((string) $request->query('cerca'));
        $numero = RegistrazioneProtocollo::daNumero($cerca);
        $termini = $request->boolean('termini');
        $progetti = $request->user()?->can('viewAny', Progetto::class) ? Progetto::query()->orderBy('nome')->get(['id', 'nome']) : collect();
        $progetto = $progetti->firstWhere('id', $request->query('progetto'));
        $rispondi = is_string($request->query('rispondi')) ? RegistrazioneProtocollo::query()->whereNull('annullata_il')->find($request->query('rispondi')) : null;

        return view('adempimenti.protocollo', [
            'anno' => $anno,
            'cerca' => $cerca,
            'termini' => $termini,
            'progetti' => $progetti,
            'progetto' => $progetto,
            'rispondi' => $rispondi,
            'segnalazione' => is_string($request->query('risposta')) ? $this->segnalazione($request->query('risposta')) : null,
            'promemoria' => $this->associazione()->impostazioni(ProtocolloSettings::class)->promemoria,
            'archiviati' => app(RegistriArchiviati::class)->riquadro($request->user(), RegistroArchiviato::PROTOCOLLO, $anno),
            'aperti' => RegistrazioneProtocollo::query()->daRiscontrare()->count(),
            'registrazioni' => RegistrazioneProtocollo::query()->with(['precedente', 'seguiti', 'progetto:id,nome'])
                // Un numero intero, i termini aperti e un progetto si cercano in tutti gli anni
                ->when($numero !== null, fn ($q) => $q->where($numero ?? []))
                ->when($termini, fn ($q) => $q->daRiscontrare()->orderBy('scadenza_il'))
                ->when($progetto, fn ($q) => $q->where('progetto_id', $progetto->id)->orderByDesc('anno'))
                ->when($numero === null && ! $termini && ! $progetto, fn ($q) => $q->where('anno', $anno))
                ->when($numero === null && $cerca !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('oggetto', "%{$cerca}%")->orWhereLike('corrispondente', "%{$cerca}%")->orWhereLike('riferimento', "%{$cerca}%")))
                ->when(isset(RegistrazioneProtocollo::VERSI[$request->query('verso')]), fn ($q) => $q->where('verso', $request->query('verso')))
                ->withCount('media')->orderByDesc('numero')->paginate(50)->withQueryString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', RegistrazioneProtocollo::class);

        $dati = $request->validate([
            'verso' => ['required', Rule::in(array_keys(RegistrazioneProtocollo::VERSI))],
            'mezzo' => ['required', Rule::in(array_keys(RegistrazioneProtocollo::MEZZI))],
            // La data del documento può precedere la registrazione, il numero segue l'anno di oggi
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::adesso()->toDateString()],
            'corrispondente' => ['required', 'string', 'max:200'],
            'oggetto' => ['required', 'string', 'max:255'],
            'riferimento' => ['nullable', 'string', 'max:100'],
            'identificativo_messaggio' => ['nullable', 'string', 'max:255'],
            'risposta_modulo_id' => ['nullable', 'string', function (string $campo, mixed $valore, Closure $fail): void {
                if ($this->segnalazione((string) $valore) === null) {
                    $fail(self::SEGNALAZIONE_NON_VALIDA);
                }
            }],
            'documento' => ['nullable', 'file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:20480'],
        ] + $this->regoleCollegamenti($request), ['documento.mimes' => 'Tipo di file non ammesso.', 'documento.max' => 'Il file supera i 20 MB.']);
        $documento = $dati['documento'] ?? null;
        $dati['identificativo_messaggio'] = RegistrazioneProtocollo::identificativo($dati['identificativo_messaggio'] ?? null);

        $registrazione = DB::transaction(function () use ($dati, $documento, $request): RegistrazioneProtocollo {
            // Con la riga bloccata: due invii insieme non danno due numeri allo stesso messaggio
            Associazione::query()->whereKey(session('associazione_id'))->lockForUpdate()->first();
            $doppione = RegistrazioneProtocollo::conIdentificativo($dati['identificativo_messaggio']);
            if ($doppione !== null) {
                throw ValidationException::withMessages(['identificativo_messaggio' => $this->giaRegistrata($doppione).' Se serve davvero un altro numero, svuota questo campo.']);
            }
            // Riletta con la riga dell'associazione bloccata: due invii insieme non danno due numeri alla stessa segnalazione
            $segnalazione = filled($dati['risposta_modulo_id'] ?? null) ? $this->segnalazione((string) $dati['risposta_modulo_id']) : null;
            if ($segnalazione === null && filled($dati['risposta_modulo_id'] ?? null)) {
                throw ValidationException::withMessages(['risposta_modulo_id' => self::SEGNALAZIONE_NON_VALIDA]);
            }
            $utente = $request->user()?->getAuthIdentifier();
            $registrazione = RegistrazioneProtocollo::registra((string) session('associazione_id'), $this->collegamenti($dati) + array_diff_key($dati, ['documento' => 1, 'precedente' => 1, 'risposta_modulo_id' => 1]) + ['registrata_da' => $utente]);
            $segnalazione?->update(['protocollo_id' => $registrazione->id, 'stato' => RispostaModulo::PROTOCOLLATA]);
            if ($documento instanceof UploadedFile) {
                CaricaAllegato::su($registrazione, $documento, $utente);
            }

            return $registrazione;
        });
        if ($documento !== null) {
            return redirect()->route('protocollo.index')->with('success', 'Protocollo '.$registrazione->numero_completo.' assegnato, con il documento allegato.');
        }

        return redirect()->route('allegati.index', ['protocollo', $registrazione])->with('success', 'Protocollo '.$registrazione->numero_completo.' assegnato. Aggiungi qui il documento.');
    }

    /** Legge una PEC o un'email per compilare il modulo: niente si salva e nessun numero si assegna. */
    public function leggiEmail(Request $request, LetturaEmail $lettura): JsonResponse
    {
        $this->authorize('create', RegistrazioneProtocollo::class);
        $file = $request->validate(['documento' => ['required', 'file', 'max:10240']], ['documento.max' => 'Il file supera i 10 MB: compila i campi a mano, si può allegare lo stesso.'])['documento'];

        try {
            $campi = $lettura->leggi((string) $file->get());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['documento' => $e->getMessage()]);
        }
        $avvisi = ['La firma del gestore non è stata controllata: verifica i dati prima di assegnare il numero.'];
        if ($campi['ricevuta']) {
            $avvisi[] = 'È una ricevuta di una PEC mandata da voi: di solito si allega alla registrazione in uscita, senza un numero nuovo.';
        }
        $doppione = RegistrazioneProtocollo::conIdentificativo($campi['identificativo_messaggio']);
        if ($doppione !== null) {
            $avvisi[] = $this->giaRegistrata($doppione);
        }

        return response()->json(['campi' => array_diff_key($campi, ['ricevuta' => 1]), 'avvisi' => $avvisi]);
    }

    /** Termine, risposta e progetto si cambiano anche dopo; il resto della registrazione no. */
    public function collega(Request $request, RegistrazioneProtocollo $registrazione): RedirectResponse
    {
        $this->authorize('update', $registrazione);
        abort_if($registrazione->annullata_il !== null, 409, 'La registrazione è annullata.');
        $dati = $request->validate($this->regoleCollegamenti($request, $registrazione) + ['evasa' => ['nullable', 'boolean']]);

        $registrazione->update($this->collegamenti($dati) + ['evasa_il' => $request->boolean('evasa') ? ($registrazione->evasa_il ?? now()) : null]);

        return redirect()->route('protocollo.index', ['anno' => $registrazione->anno, 'cerca' => $registrazione->numero_completo])->with('success', 'Termine e collegamenti salvati.');
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $this->authorize('impostazioni', RegistrazioneProtocollo::class);
        $request->validate(['promemoria' => ['boolean']]);
        $this->associazione()->impostazioni(ProtocolloSettings::class)->aggiorna(['promemoria' => $request->boolean('promemoria')]);

        return redirect()->route('protocollo.index')->with('success', 'Impostazioni salvate.');
    }

    public function annulla(Request $request, RegistrazioneProtocollo $registrazione): RedirectResponse
    {
        $this->authorize('update', $registrazione);

        $dati = $request->validate(['motivo_annullo' => ['required', 'string', 'max:255']], [], ['motivo_annullo' => 'motivo']);
        if ($registrazione->annullata_il === null) {
            $registrazione->update($dati + ['annullata_il' => now()]);
        }

        return redirect()->route('protocollo.index', ['anno' => $registrazione->anno])->with('success', 'Registrazione annullata: il numero resta nel registro.');
    }

    public function pdf(Request $request): Response
    {
        $this->authorize('viewAny', RegistrazioneProtocollo::class);
        $anno = $this->anno($request);
        $associazione = $this->associazione();

        Annota::esportazione(RegistrazioneProtocollo::class, "Registro di protocollo {$anno}", RegistrazioneProtocollo::query()->where('anno', $anno));

        return Pdf::loadView('adempimenti.pdf.protocollo', [
            'anno' => $anno,
            'registrazioni' => RegistrazioneProtocollo::query()->where('anno', $anno)->orderBy('numero')->with('precedente')->get(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape')->download('protocollo-'.$anno.'.pdf');
    }

    /** @return array<string, list<mixed>> */
    private function regoleCollegamenti(Request $request, ?RegistrazioneProtocollo $di = null): array
    {
        return [
            'scadenza_il' => ['nullable', 'date_format:Y-m-d'],
            'precedente' => ['nullable', 'string', 'max:20', function (string $campo, mixed $valore, Closure $fail) use ($di): void {
                $trovata = $this->precedente((string) $valore);
                if ($trovata === null) {
                    $fail('Non c\'è una registrazione con questo numero: scrivilo come 0012/'.OraItaliana::oggi()->year.'.');
                } elseif ($di !== null && [$trovata->anno, $trovata->numero] >= [$di->anno, $di->numero]) {
                    // Così non si creano catene che tornano al punto di partenza
                    $fail('Si può rispondere solo a una registrazione precedente.');
                }
            }],
            // Chi non vede i progetti non li cambia
            'progetto_id' => $request->user()?->can('viewAny', Progetto::class)
                ? ['nullable', 'uuid', Rule::exists('progetti', 'id')->where('associazione_id', (string) session('associazione_id'))] : ['exclude'],
        ];
    }

    /**
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function collegamenti(array $dati): array
    {
        return ['precedente_id' => $this->precedente((string) ($dati['precedente'] ?? ''))?->id, 'scadenza_il' => $dati['scadenza_il'] ?? null]
            + (array_key_exists('progetto_id', $dati) ? ['progetto_id' => $dati['progetto_id']] : []);
    }

    private function precedente(string $numero): ?RegistrazioneProtocollo
    {
        $chiave = RegistrazioneProtocollo::daNumero($numero);

        return $chiave === null ? null : RegistrazioneProtocollo::query()->where($chiave)->first();
    }

    /** Risposta a un modulo ancora da protocollare, solo per chi ne segue l'istruttoria. */
    private function segnalazione(string $id): ?RispostaModulo
    {
        $risposta = RispostaModulo::query()->with(['modulo', 'protocollo'])->find($id);

        return $risposta !== null && Gate::allows('istruisci', $risposta) && $risposta->daProtocollare() ? $risposta : null;
    }

    private function giaRegistrata(RegistrazioneProtocollo $registrazione): string
    {
        return 'Questo messaggio è già registrato con il numero '.$registrazione->numero_completo.'.';
    }

    private function anno(Request $request): int
    {
        return min(max((int) $request->query('anno', (string) OraItaliana::oggi()->year), 2000), OraItaliana::oggi()->year);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
