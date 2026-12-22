<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RegistrazioneProtocollo;
use App\Services\Struttura\LogoAssociazione;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Protocollo della corrispondenza in entrata e in uscita.
 */
class ProtocolloController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RegistrazioneProtocollo::class);

        $anno = $this->anno($request);
        $cerca = trim((string) $request->query('cerca'));

        return view('adempimenti.protocollo', [
            'anno' => $anno,
            'cerca' => $cerca,
            'registrazioni' => RegistrazioneProtocollo::query()->where('anno', $anno)
                ->when($cerca !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('oggetto', "%{$cerca}%")->orWhereLike('corrispondente', "%{$cerca}%")->orWhereLike('riferimento', "%{$cerca}%")))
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
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'corrispondente' => ['required', 'string', 'max:200'],
            'oggetto' => ['required', 'string', 'max:255'],
            'riferimento' => ['nullable', 'string', 'max:100'],
        ]);

        $registrazione = DB::transaction(function () use ($dati, $request): RegistrazioneProtocollo {
            Associazione::query()->whereKey((string) session('associazione_id'))->lockForUpdate()->first();
            $anno = Carbon::today()->year;

            return RegistrazioneProtocollo::create($dati + [
                'anno' => $anno,
                'numero' => 1 + (int) RegistrazioneProtocollo::query()->where('anno', $anno)->max('numero'),
                'registrata_da' => $request->user()?->getAuthIdentifier(),
            ]);
        });

        return redirect()->route('allegati.index', ['protocollo', $registrazione])->with('success', 'Protocollo '.$registrazione->numero_completo.' assegnato. Aggiungi qui il documento.');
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

        return Pdf::loadView('adempimenti.pdf.protocollo', [
            'anno' => $anno,
            'registrazioni' => RegistrazioneProtocollo::query()->where('anno', $anno)->orderBy('numero')->get(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape')->download('protocollo-'.$anno.'.pdf');
    }

    private function anno(Request $request): int
    {
        return min(max((int) $request->query('anno', (string) now()->year), 2000), now()->year);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
