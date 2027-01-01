<?php

namespace App\Http\Controllers\Fatture;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fatture\FatturaEmessaRequest;
use App\Models\Associazione;
use App\Models\ContattoEsterno;
use App\Models\FatturaEmessa;
use App\Rules\Iban;
use App\Services\Economia\PdfContabili;
use App\Services\Fatture\FatturaXml;
use App\Services\Fatture\FattureService;
use App\Settings\FatturazioneSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Fatture emesse: bozze, emissione con numero e file XML, copia in PDF,
 * incasso in prima nota.
 */
class FatturaEmessaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private FattureService $fatture) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', FatturaEmessa::class);

        $anno = (int) $request->query('anno', (string) OraItaliana::oggi()->year);

        return view('fatture.index', [
            'fatture' => FatturaEmessa::query()->with(['contattoEsterno', 'noteCredito'])->whereYear('data', $anno)
                ->orderByDesc('data')->orderByDesc('numero')->paginate(25)->withQueryString(),
            'anno' => $anno,
            'associazione' => $this->associazione(),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', FatturaEmessa::class);

        // Nota di credito: parte dalla fattura da rettificare
        $origine = $request->query('rettifica')
            ? FatturaEmessa::query()->where('stato', FatturaEmessa::STATO_EMESSA)->where('tipo', FatturaEmessa::TIPO_FATTURA)->findOrFail((string) $request->query('rettifica'))
            : null;
        $fattura = $origine?->replicate(['numero', 'anno', 'progressivo_invio', 'xml', 'incassata_il', 'scadenza', 'cliente', 'compensata']) ?? new FatturaEmessa(['righe' => [], 'aliquota_iva' => 22]);
        if ($origine !== null) {
            $fattura->fill(['tipo' => FatturaEmessa::TIPO_NOTA_CREDITO, 'fattura_collegata_id' => $origine->id, 'causale' => 'Storno della fattura '.$origine->numeroCompleto()]);
        }
        $fattura->data = OraItaliana::giorno();

        return $this->modulo($fattura);
    }

    public function store(FatturaEmessaRequest $request): RedirectResponse
    {
        $this->authorize('create', FatturaEmessa::class);

        $fattura = FatturaEmessa::create($request->dati());

        return redirect()->route('fatture.show', $fattura)->with('success', 'Bozza salvata: controllala ed emettila.');
    }

    public function show(Request $request, FatturaEmessa $fattura): View
    {
        $this->authorize('view', $fattura);

        $associazione = $this->associazione();

        return view('fatture.show', [
            'fattura' => $fattura,
            'associazione' => $associazione,
            'cliente' => $fattura->cliente ?? $fattura->contattoEsterno?->toArray() ?? [],
            'manca' => $fattura->isBozza() ? app(FatturaXml::class)->mancanti($associazione, $fattura->contattoEsterno) : [],
            'nomeFile' => $fattura->isBozza() ? null : FatturaXml::nomeFile($associazione, $fattura),
            'recapiti' => $request->user()?->vedeRecapiti() === true,
        ]);
    }

    public function edit(FatturaEmessa $fattura): View
    {
        $this->authorize('update', $fattura);
        abort_unless($fattura->isBozza(), 404);

        return $this->modulo($fattura);
    }

    public function update(FatturaEmessaRequest $request, FatturaEmessa $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);
        abort_unless($fattura->isBozza(), 403, 'Una fattura emessa non si modifica.');

        $fattura->update($request->dati());

        return redirect()->route('fatture.show', $fattura)->with('success', 'Bozza aggiornata.');
    }

    public function destroy(FatturaEmessa $fattura): RedirectResponse
    {
        $this->authorize('delete', $fattura);
        // Una fattura numerata, anche se riaperta, lascerebbe un buco
        abort_unless($fattura->isBozza() && $fattura->numero === null, 403, 'Una fattura numerata non si elimina.');

        $fattura->delete();

        return redirect()->route('fatture.index')->with('success', 'Bozza eliminata.');
    }

    public function emetti(FatturaEmessa $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);

        $this->fatture->emetti($fattura);

        return redirect()->route('fatture.show', $fattura)->with('success', 'Fattura emessa: scarica il file XML e caricalo sul portale dell\'Agenzia delle entrate.');
    }

    public function riapri(FatturaEmessa $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);

        $this->fatture->riapri($fattura);

        return redirect()->route('fatture.edit', $fattura)->with('success', 'Fattura riaperta: numero e anno restano gli stessi.');
    }

    public function incassa(Request $request, FatturaEmessa $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);

        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'metodo' => ['nullable', 'string', 'max:50'],
        ]);
        $this->fatture->incassa($fattura, $dati['data'], $dati['metodo'] ?? null, $request->user()?->id);

        return redirect()->route('fatture.show', $fattura)->with('success', 'Incasso registrato in prima nota.');
    }

    public function annullaIncasso(FatturaEmessa $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);

        $this->fatture->annullaPagamento($fattura);

        return redirect()->route('fatture.show', $fattura)->with('success', 'Incasso annullato e movimento tolto dalla prima nota.');
    }

    public function xml(Request $request, FatturaEmessa $fattura): Response
    {
        $this->authorize('view', $fattura);
        // Il file ha indirizzo e codice fiscale del cliente
        abort_unless($request->user()?->vedeRecapiti() === true, 403);
        abort_if($fattura->xml === null, 404);

        return response($fattura->xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="'.FatturaXml::nomeFile($this->associazione(), $fattura).'"',
        ]);
    }

    public function pdf(Request $request, PdfContabili $pdf, FatturaEmessa $fattura): Response
    {
        $this->authorize('view', $fattura);

        return $pdf->fattura($this->associazione(), $fattura, $request->user()?->vedeRecapiti() === true)->download('fattura-'.str_replace('/', '-', $fattura->numeroCompleto()).'.pdf');
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);

        $dati = $request->validate([
            'regime_fiscale' => ['required', Rule::in(array_keys(FatturazioneSettings::REGIMI))],
            'iban' => ['nullable', 'string', 'max:42', new Iban],
            'ultimo_numero' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'ultimo_numero_anno' => ['nullable', 'integer', 'min:2000', 'max:2100', 'required_with:ultimo_numero'],
            // Come appare nel nome del file: fino a cinque cifre o lettere, in base 36
            'ultimo_progressivo' => ['nullable', 'regex:/^[0-9A-Za-z]{1,5}$/'],
        ], ['ultimo_progressivo.regex' => 'Scrivi le ultime cinque cifre o lettere del nome del file, per esempio 00040.']);
        $dati['ultimo_progressivo'] = (int) base_convert((string) ($dati['ultimo_progressivo'] ?? '0'), 36, 10);
        $associazione->fatturazione()->aggiorna($dati);

        return redirect()->route('fatture.index')->with('success', 'Dati per le fatture salvati.');
    }

    private function modulo(FatturaEmessa $fattura): View
    {
        return view('fatture.form', [
            'fattura' => $fattura,
            'clienti' => ContattoEsterno::query()->orderBy('nome')->get(['id', 'nome', 'partita_iva']),
            'emesse' => FatturaEmessa::query()->where('stato', FatturaEmessa::STATO_EMESSA)->where('tipo', FatturaEmessa::TIPO_FATTURA)
                ->orderByDesc('data')->limit(200)->get(),
        ]);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
