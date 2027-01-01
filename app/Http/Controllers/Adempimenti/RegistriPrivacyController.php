<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\TrattamentoDati;
use App\Models\ViolazioneDati;
use App\Services\Asd\PanoramicaAsd;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Registro dei trattamenti e registro delle violazioni dei dati.
 */
class RegistriPrivacyController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', TrattamentoDati::class);

        return view('adempimenti.privacy', [
            'trattamenti' => TrattamentoDati::query()->orderBy('nome')->get(),
            'violazioni' => ViolazioneDati::query()->withCount('media')->orderByDesc('scoperta_il')->get(),
        ]);
    }

    /** Aggiunge le voci comuni che mancano ancora. */
    public function tipici(): RedirectResponse
    {
        $this->authorize('create', TrattamentoDati::class);

        foreach (TrattamentoDati::TIPICI as $voce) {
            TrattamentoDati::query()->firstOrCreate(['nome' => $voce['nome']], $voce);
        }

        return redirect()->route('privacy-registri.index')->with('success', 'Voci aggiunte: adattale alla tua associazione.');
    }

    public function edit(TrattamentoDati $trattamento): View
    {
        $this->authorize('update', $trattamento);

        return view('adempimenti.trattamento', ['trattamento' => $trattamento]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', TrattamentoDati::class);

        TrattamentoDati::create($this->valida($request));

        return redirect()->route('privacy-registri.index')->with('success', 'Trattamento aggiunto.');
    }

    public function update(Request $request, TrattamentoDati $trattamento): RedirectResponse
    {
        $this->authorize('update', $trattamento);

        $trattamento->update($this->valida($request));

        return redirect()->route('privacy-registri.index')->with('success', 'Trattamento salvato.');
    }

    public function destroy(TrattamentoDati $trattamento): RedirectResponse
    {
        $this->authorize('delete', $trattamento);

        $trattamento->delete();

        return redirect()->route('privacy-registri.index')->with('success', 'Trattamento eliminato.');
    }

    public function violazione(Request $request): RedirectResponse
    {
        $this->authorize('create', ViolazioneDati::class);

        ViolazioneDati::create($this->validaViolazione($request));

        return redirect()->route('privacy-registri.index')->with('success', 'Violazione registrata.');
    }

    public function modificaViolazione(ViolazioneDati $violazione): View
    {
        $this->authorize('update', $violazione);

        return view('adempimenti.violazione', ['violazione' => $violazione]);
    }

    public function aggiornaViolazione(Request $request, ViolazioneDati $violazione): RedirectResponse
    {
        $this->authorize('update', $violazione);

        $violazione->update($this->validaViolazione($request));

        return redirect()->route('privacy-registri.index')->with('success', 'Violazione aggiornata.');
    }

    public function pdf(): Response
    {
        $this->authorize('viewAny', TrattamentoDati::class);

        $associazione = $this->associazione();

        return Pdf::loadView('adempimenti.pdf.trattamenti', [
            'trattamenti' => TrattamentoDati::query()->orderBy('nome')->get(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape')->download('registro-trattamenti.pdf');
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:150'],
            'finalita' => ['required', 'string', 'max:5000'],
            'base_giuridica' => ['required', 'string', 'max:255'],
            'interessati' => ['required', 'string', 'max:255'],
            'dati' => ['required', 'string', 'max:5000'],
            'destinatari' => ['nullable', 'string', 'max:5000'],
            'trasferimenti' => ['nullable', 'string', 'max:255'],
            'conservazione' => ['required', 'string', 'max:255'],
            'misure' => ['nullable', 'string', 'max:5000'],
            'rivisto_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], [], ['finalita' => 'finalità', 'dati' => 'categorie di dati', 'rivisto_il' => 'data della revisione']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validaViolazione(Request $request): array
    {
        // Gli orari si scrivono all'ora italiana, l'applicazione lavora in UTC
        $adesso = 'before_or_equal:'.now(PanoramicaAsd::FUSO_EVENTI)->format('Y-m-d\TH:i');

        return $request->validate([
            'scoperta_il' => ['required', 'date_format:Y-m-d\TH:i', $adesso],
            'descrizione' => ['required', 'string', 'max:5000'],
            'dati_coinvolti' => ['required', 'string', 'max:255'],
            'interessati_numero' => ['nullable', 'integer', 'min:0', 'max:4000000'],
            'conseguenze' => ['nullable', 'string', 'max:5000'],
            'misure' => ['nullable', 'string', 'max:5000'],
            'rischio' => ['required', Rule::in(array_keys(ViolazioneDati::RISCHI))],
            // Senza notifica il motivo va documentato (art. 33 comma 5)
            'motivazione_rischio' => ['nullable', 'string', 'max:5000', 'required_if:rischio,improbabile'],
            'notificata_il' => ['nullable', 'date_format:Y-m-d\TH:i', 'after_or_equal:scoperta_il', $adesso],
            'interessati_avvisati_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], ['motivazione_rischio.required_if' => 'Scrivi perché il rischio è improbabile: serve se non notifichi al Garante.'], ['scoperta_il' => 'data della scoperta', 'notificata_il' => 'data della notifica', 'interessati_avvisati_il' => "data dell'avviso agli interessati"]);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
