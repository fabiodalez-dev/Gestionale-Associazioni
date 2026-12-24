<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PolizzaVolontari;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use App\Services\Struttura\LogoAssociazione;
use App\Support\CellaSicura;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Registro dei volontari e polizze assicurative.
 */
class RegistroVolontariController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', VolontarioRegistro::class);

        $polizze = PolizzaVolontari::query()->orderByDesc('al')->get();
        $attivi = VolontarioRegistro::query()->attivi()->selectRaw('sezione, count(*) as numero')->groupBy('sezione')->pluck('numero', 'sezione');
        $valide = $polizze->filter(fn (PolizzaVolontari $p) => today()->betweenIncluded($p->dal, $p->al));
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
            // Dall'anagrafica solo i campi lasciati vuoti
            $request->merge([
                'nome' => $request->input('nome') ?: $socio->nome,
                'cognome' => $request->input('cognome') ?: $socio->cognome,
                'codice_fiscale' => $request->input('codice_fiscale') ?: $socio->codice_fiscale,
                'nato_a' => $request->input('nato_a') ?: $socio->luogo_nascita,
                'nato_il' => $request->input('nato_il') ?: $socio->data_nascita?->toDateString(),
                'residenza' => $request->input('residenza') ?: trim(implode(' ', array_filter([$socio->indirizzo, $socio->cap, $socio->citta, $socio->provincia]))),
            ]);
        }
        $dati = $this->valida($request);

        DB::transaction(function () use ($dati, $socio): void {
            Associazione::query()->whereKey((string) session('associazione_id'))->lockForUpdate()->first();
            VolontarioRegistro::create($dati + ['socio_id' => $socio?->id, 'numero' => 1 + (int) VolontarioRegistro::query()->max('numero')]);
        });

        return redirect()->route('registro-volontari.index')->with('success', 'Volontario iscritto. Comunicalo alla compagnia di assicurazione.');
    }

    public function edit(VolontarioRegistro $volontario): View
    {
        $this->authorize('update', $volontario);

        return view('adempimenti.volontario', ['volontario' => $volontario]);
    }

    public function update(Request $request, VolontarioRegistro $volontario): RedirectResponse
    {
        $this->authorize('update', $volontario);

        $volontario->update($this->valida($request));

        return redirect()->route('registro-volontari.index')->with('success', 'Iscrizione aggiornata.');
    }

    public function pdf(): Response
    {
        $this->authorize('viewAny', VolontarioRegistro::class);

        $associazione = $this->associazione();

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

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        $request->merge(['codice_fiscale' => strtoupper((string) preg_replace('/\s+/', '', (string) $request->input('codice_fiscale'))) ?: null]);

        return $request->validate([
            'sezione' => ['required', Rule::in(array_keys(VolontarioRegistro::SEZIONI))],
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'codice_fiscale' => ['nullable', 'string', 'max:16', 'codice_fiscale', 'required_without_all:nato_a,nato_il'],
            'nato_a' => ['nullable', 'string', 'max:150', 'required_without:codice_fiscale'],
            'nato_il' => ['nullable', 'date_format:Y-m-d', 'before:today', 'required_without:codice_fiscale'],
            'residenza' => ['required', 'string', 'max:255'],
            'iniziato_il' => ['required', 'date_format:Y-m-d'],
            'cessato_il' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:iniziato_il'],
        ], ['codice_fiscale.required_without_all' => 'Serve il codice fiscale, o luogo e data di nascita.'], ['iniziato_il' => 'inizio', 'cessato_il' => 'fine']);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
