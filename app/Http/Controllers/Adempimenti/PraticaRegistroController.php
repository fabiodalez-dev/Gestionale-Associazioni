<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PraticaRegistro;
use App\Services\Adempimenti\DatiRegistri;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pratiche del RUNTS e del Registro delle attività sportive: termini,
 * documenti da preparare e dati da riportare sui portali.
 */
class PraticaRegistroController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', PraticaRegistro::class);

        return view('adempimenti.pratiche', [
            'pratiche' => PraticaRegistro::query()->orderByRaw('conclusa_il is not null')->orderByDesc('evento_il')->paginate(25),
            'tipi' => $this->tipi(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', PraticaRegistro::class);

        $pratica = PraticaRegistro::create($request->validate([
            'tipo' => ['required', Rule::in(array_keys($this->tipi()))],
            'evento_il' => ['required', 'date_format:Y-m-d'],
        ], [], ['evento_il' => 'data']));

        return redirect()->route('pratiche.show', $pratica)->with('success', 'Pratica aperta.');
    }

    public function show(PraticaRegistro $pratica, DatiRegistri $dati): View
    {
        $this->authorize('view', $pratica);

        return view('adempimenti.pratica', [
            'pratica' => $pratica,
            'tipo' => PraticaRegistro::TIPI[$pratica->tipo],
            'dati' => $dati->perPratica($this->associazione(), $pratica),
            'attivita' => $pratica->tipo === 'sport' ? $dati->attivita($pratica->evento_il->year) : [],
        ]);
    }

    public function update(Request $request, PraticaRegistro $pratica): RedirectResponse
    {
        $this->authorize('update', $pratica);

        $dati = $request->validate([
            'documenti' => ['array'],
            'documenti.*' => ['integer', 'min:0', 'max:20'],
            'inviata_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'numero_pratica' => ['nullable', 'string', 'max:60'],
            'conclusa_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:inviata_il'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);
        $pratica->update(['documenti' => array_map(intval(...), $dati['documenti'] ?? [])] + $dati);

        return redirect()->route('pratiche.show', $pratica)->with('success', 'Pratica salvata.');
    }

    public function destroy(PraticaRegistro $pratica): RedirectResponse
    {
        $this->authorize('delete', $pratica);

        $pratica->delete();

        return redirect()->route('pratiche.index')->with('success', 'Pratica eliminata.');
    }

    /** Attività dell'anno per il Registro dello sport, in CSV. */
    public function export(PraticaRegistro $pratica, DatiRegistri $dati): StreamedResponse
    {
        $this->authorize('view', $pratica);
        abort_unless($pratica->tipo === 'sport', 404);

        return response()->streamDownload(function () use ($dati, $pratica): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Attività', 'Tipo', 'Disciplina', 'Dal', 'Al', 'Partecipanti'], ';', escape: '');
            foreach ($dati->attivita($pratica->evento_il->year) as $riga) {
                fputcsv($out, CellaSicura::riga(array_values($riga)), ';', escape: '');
            }
            fclose($out);
        }, 'attivita-'.$pratica->evento_il->year.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Il Registro dello sport interessa solo alle ASD e SSD.
     *
     * @return array<string, array{registro: string, nome: string, evento: string, termine: string|null, documenti: list<string>}>
     */
    private function tipi(): array
    {
        return $this->associazione()->asd()->attiva ? PraticaRegistro::TIPI : array_diff_key(PraticaRegistro::TIPI, ['sport' => true]);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
