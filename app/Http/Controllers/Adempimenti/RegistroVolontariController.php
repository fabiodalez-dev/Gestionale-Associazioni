<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PolizzaVolontari;
use App\Models\RegistroArchiviato;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use App\Services\Registro\RegistriArchiviati;
use App\Services\RegistroAttivita\Annota;
use App\Services\Struttura\LogoAssociazione;
use App\Services\VolontariTurni\RegistroVolontari;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Registro dei volontari e polizze assicurative.
 */
class RegistroVolontariController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly RegistroVolontari $registro) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', VolontarioRegistro::class);

        $polizze = PolizzaVolontari::query()->orderByDesc('al')->get();
        $attivi = VolontarioRegistro::query()->attivi()->selectRaw('sezione, count(*) as numero')->groupBy('sezione')->pluck('numero', 'sezione');
        $valide = $polizze->filter(fn (PolizzaVolontari $p) => OraItaliana::giorno()->betweenIncluded($p->dal, $p->al));
        $scoperte = [];
        $daAssicurare = 0;
        foreach (VolontarioRegistro::SEZIONI as $sezione => $nome) {
            $sue = $valide->filter(fn (PolizzaVolontari $p) => in_array($p->copertura, ['tutti', $sezione], true));
            $numero = (int) ($attivi[$sezione] ?? 0);
            if ($numero === 0 || $sue->contains('tipo', 'collettiva')) {
                continue;
            }
            // Una polizza numerica copre solo le persone dichiarate
            $daAssicurare += $numero;
            if ((int) $sue->sum('persone') < $numero) {
                $scoperte[] = $nome.' ('.$numero.' in attività, '.(int) $sue->sum('persone').' assicurati)';
            }
        }
        $assicurate = (int) $valide->where('tipo', 'numerica')->sum('persone');
        if ($scoperte === [] && $assicurate < $daAssicurare) {
            $scoperte[] = 'tutte le sezioni insieme ('.$daAssicurare.' in attività, '.$assicurate.' assicurati)';
        }

        return view('adempimenti.volontari', [
            'volontari' => VolontarioRegistro::query()->when($request->query('stato') !== 'tutti', fn ($q) => $q->attivi())->orderByDesc('numero')->paginate(50)->withQueryString(),
            'tutti' => $request->query('stato') === 'tutti',
            'attivi' => $attivi,
            'polizze' => $polizze,
            'scoperte' => $scoperte,
            'archiviati' => app(RegistriArchiviati::class)->riquadro($request->user(), RegistroArchiviato::VOLONTARI),
            'daIscrivere' => $this->registro->daIscrivere(),
            'daVerificare' => $this->registro->daVerificare(),
            'numeroSocio' => $request->string('numero_socio')->limit(50, '')->toString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', VolontarioRegistro::class);

        $socio = null;
        if ($request->filled('numero_socio')) {
            $socio = Socio::query()->where('numero_socio', $request->input('numero_socio'))->first();
            if ($socio === null) {
                return back()->withErrors(['numero_socio' => 'Nessun socio con questo numero.'])->withInput();
            }
            $this->registro->completa($request, $socio);
        }
        $dati = $this->registro->valida($request);
        $this->registro->unaSolaAttiva($socio?->id, $dati['cessato_il'] ?? null);
        $senzaScheda = $socio === null ? null : $this->registro->aperte($socio)->whereNull('socio_id')->first();
        if ($senzaScheda !== null) {
            return back()->withErrors(['numero_socio' => "Nel registro c'è già il n. {$senzaScheda->numero} con questo codice fiscale: aprilo e scrivi il numero del socio."])->withInput();
        }
        $this->registro->iscrivi((string) session('associazione_id'), $dati, $socio);

        return redirect()->route('registro-volontari.index')->with('success', 'Volontario iscritto. Comunicalo alla compagnia di assicurazione.');
    }

    public function edit(Request $request, VolontarioRegistro $volontario): View
    {
        $this->authorize('update', $volontario);

        return view('adempimenti.volontario', [
            'volontario' => $volontario,
            // Dal riquadro dei soci da iscrivere: il numero è già scritto, si salva dopo averlo controllato
            'numeroSocio' => $volontario->socio()->withoutGlobalScopes()->value('numero_socio') ?? $request->string('numero_socio')->limit(50, '')->toString(),
        ]);
    }

    public function update(Request $request, VolontarioRegistro $volontario): RedirectResponse
    {
        $this->authorize('update', $volontario);

        $dati = $this->registro->valida($request);
        if ($request->has('numero_socio')) {
            $dati['socio_id'] = $this->registro->socioDa($request->string('numero_socio')->trim()->toString(), $volontario, $dati['codice_fiscale'] ?? null);
        }
        $nuovi = $dati + ['socio_id' => $volontario->socio_id, 'cessato_il' => $volontario->cessato_il?->toDateString()];
        $this->registro->unaSolaAttiva($nuovi['socio_id'], $nuovi['cessato_il'], $volontario);
        $volontario->update($dati);

        return redirect()->route('registro-volontari.index')->with('success', 'Iscrizione aggiornata.');
    }

    public function pdf(): Response
    {
        $this->authorize('viewAny', VolontarioRegistro::class);

        $associazione = $this->associazione();

        Annota::esportazione(VolontarioRegistro::class, 'Registro dei volontari (PDF)', VolontarioRegistro::query());

        return Pdf::loadView('adempimenti.pdf.volontari', [
            'volontari' => VolontarioRegistro::query()->orderBy('numero')->get(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape')->download('registro-volontari.pdf');
    }

    /** Elenco dei volontari attivi per la compagnia di assicurazione. */
    public function export(): StreamedResponse
    {
        $this->authorize('viewAny', VolontarioRegistro::class);

        Annota::esportazione(VolontarioRegistro::class, 'Volontari attivi per l\'assicurazione', VolontarioRegistro::query()->attivi());

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Numero', 'Cognome', 'Nome', 'Codice fiscale', 'Nato a', 'Nato il', 'Residenza', 'Sezione', 'Inizio'], ';', escape: '');
            foreach (VolontarioRegistro::query()->attivi()->orderBy('numero')->get() as $v) {
                fputcsv($out, CellaSicura::riga([$v->numero, $v->cognome, $v->nome, $v->codice_fiscale, $v->nato_a, $v->nato_il?->format('d/m/Y'), $v->residenza, VolontarioRegistro::SEZIONI[$v->sezione] ?? $v->sezione, $v->iniziato_il->format('d/m/Y')]), ';', escape: '');
            }
            fclose($out);
        }, 'volontari-attivi.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function polizza(Request $request): RedirectResponse
    {
        $this->authorize('create', PolizzaVolontari::class);

        PolizzaVolontari::create($request->validate([
            'compagnia' => ['required', 'string', 'max:150'],
            'numero' => ['required', 'string', 'max:60'],
            'tipo' => ['required', Rule::in(array_keys(PolizzaVolontari::TIPI))],
            'copertura' => ['required', Rule::in(array_keys(PolizzaVolontari::COPERTURE))],
            'persone' => ['nullable', 'integer', 'min:1', 'max:60000', 'required_if:tipo,numerica'],
            'dal' => ['required', 'date_format:Y-m-d'],
            'al' => ['required', 'date_format:Y-m-d', 'after:dal'],
            'giorni_denuncia' => ['nullable', 'integer', 'min:1', 'max:365'],
        ], ['persone.required_if' => 'Per una polizza numerica scrivi quante persone copre.']));

        return redirect()->route('registro-volontari.index')->with('success', 'Polizza registrata: la scadenza è nello scadenzario.');
    }

    /** Giorni per denunciare un sinistro: si possono scrivere anche dopo. */
    public function aggiornaPolizza(Request $request, PolizzaVolontari $polizza): RedirectResponse
    {
        $this->authorize('update', $polizza);
        $polizza->update($request->validate(['giorni_denuncia' => ['nullable', 'integer', 'min:1', 'max:365']]));

        return redirect()->route('registro-volontari.index')->with('success', 'Polizza aggiornata.');
    }

    public function eliminaPolizza(PolizzaVolontari $polizza): RedirectResponse
    {
        $this->authorize('delete', $polizza);
        if (Sinistro::query()->where('polizza_id', $polizza->id)->exists()) {
            return back()->with('error', 'La polizza è collegata a un infortunio: serve per la denuncia e il registro, quindi resta.');
        }

        $polizza->delete();

        return redirect()->route('registro-volontari.index')->with('success', 'Polizza eliminata.');
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
