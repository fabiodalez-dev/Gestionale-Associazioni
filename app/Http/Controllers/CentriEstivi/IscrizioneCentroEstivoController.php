<?php

namespace App\Http\Controllers\CentriEstivi;

use App\Http\Controllers\Controller;
use App\Http\Requests\CentriEstivi\IscrizioneCentroEstivoRequest;
use App\Models\CentroEstivo;
use App\Models\IscrizioneCentroEstivo;
use App\Models\PeriodoCentroEstivo;
use App\Services\CentriEstivi\ElencoIscritti;
use App\Services\CentriEstivi\IscrizioneCentroEstivoException;
use App\Services\CentriEstivi\IscrizioniCentroEstivo;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Iscrizioni ai centri estivi (#112): nuova iscrizione con scelta di periodi
 * e servizi, modifica, annullamento, elenco degli iscritti per periodo ed
 * export CSV. Le regole su posti, totale e quota sono in IscrizioniCentroEstivo.
 */
class IscrizioneCentroEstivoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly IscrizioniCentroEstivo $iscrizioni,
        private readonly ElencoIscritti $elenco,
    ) {}

    public function create(CentroEstivo $centro): View
    {
        $this->authorize('iscrivi', $centro);

        return $this->modulo($centro, new IscrizioneCentroEstivo);
    }

    public function store(IscrizioneCentroEstivoRequest $request, CentroEstivo $centro): RedirectResponse
    {
        $this->authorize('iscrivi', $centro);

        try {
            $iscrizione = $this->iscrizioni->iscrivi($centro, $request->socio(), $request->periodoIds(), $request->servizioIds(), $request->note());
        } catch (IscrizioneCentroEstivoException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('centri-estivi.show', $centro)
            ->with('success', 'Iscrizione registrata: totale € '.number_format((float) $iscrizione->totale, 2, ',', '.')
                .((float) $iscrizione->totale > 0 ? ', quota da pagare creata.' : '.'));
    }

    public function edit(CentroEstivo $centro, IscrizioneCentroEstivo $iscrizione): View
    {
        $this->authorize('update', $centro);
        $this->delCentro($centro, $iscrizione);

        return $this->modulo($centro, $iscrizione->load(['socio' => fn ($q) => $q->withTrashed(), 'periodi', 'servizi', 'quota']));
    }

    public function update(IscrizioneCentroEstivoRequest $request, CentroEstivo $centro, IscrizioneCentroEstivo $iscrizione): RedirectResponse
    {
        $this->authorize('update', $centro);
        $this->delCentro($centro, $iscrizione);

        try {
            $iscrizione = $this->iscrizioni->modifica($iscrizione, $request->periodoIds(), $request->servizioIds(), $request->note());
        } catch (IscrizioneCentroEstivoException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('centri-estivi.show', $centro)
            ->with('success', 'Iscrizione aggiornata: totale € '.number_format((float) $iscrizione->totale, 2, ',', '.').'.');
    }

    public function annulla(CentroEstivo $centro, IscrizioneCentroEstivo $iscrizione): RedirectResponse
    {
        $this->authorize('update', $centro);
        $this->delCentro($centro, $iscrizione);

        $quotaPagata = $this->iscrizioni->annulla($iscrizione);

        return redirect()
            ->route('centri-estivi.show', $centro)
            ->with($quotaPagata ? 'warning' : 'success', $quotaPagata
                ? 'Iscrizione annullata e posti liberati. La quota era già pagata e resta registrata: l\'eventuale rimborso va registrato a parte.'
                : 'Iscrizione annullata: posti liberati ed eventuale quota da pagare eliminata.');
    }

    public function iscritti(Request $request, CentroEstivo $centro): View
    {
        $this->authorize('view', $centro);

        $periodo = $this->periodoRichiesto($request, $centro);

        return view('centri-estivi.iscritti', [
            'centro' => $centro,
            'periodi' => $centro->periodi()->get(),
            'periodo' => $periodo,
            'righe' => $this->elenco->righe($centro, $periodo),
        ]);
    }

    public function esportaCsv(Request $request, CentroEstivo $centro): StreamedResponse
    {
        $this->authorize('view', $centro);

        $periodo = $this->periodoRichiesto($request, $centro);
        $righe = $this->elenco->righe($centro, $periodo);

        $nome = 'iscritti-'.str($centro->nome)->slug().'-'.$centro->anno
            .($periodo !== null ? '-'.str($periodo->nome)->slug() : '').'.csv';

        return response()->streamDownload(function () use ($righe) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per compatibilità Excel
            fwrite($out, "\xEF\xBB\xBF");
            // escape '': la barra inversa non è un carattere speciale nel CSV
            // standard e l'escape proprietario di fputcsv sposta i confini delle celle
            fputcsv($out, CellaSicura::riga([
                'Cognome', 'Nome', 'Data di nascita', 'Età', 'Periodi', 'Servizi',
                'Tutore o referente', 'Telefono', 'Email', 'Totale', 'Quota', 'Note',
            ]), separator: ';', escape: '');

            foreach ($righe as $riga) {
                $iscrizione = $riga['iscrizione'];
                $quota = $iscrizione->quota;
                fputcsv($out, CellaSicura::riga([
                    $riga['socio']->cognome,
                    $riga['socio']->nome,
                    (string) $riga['socio']->data_nascita?->format('d/m/Y'),
                    $riga['eta'] !== null ? (string) $riga['eta'] : '',
                    $riga['periodi'],
                    $riga['servizi'],
                    $riga['contatto'],
                    $riga['telefono'],
                    $riga['email'],
                    number_format((float) $iscrizione->totale, 2, ',', ''),
                    $quota !== null ? $quota->statoCalcolato() : '',
                    (string) $iscrizione->note,
                ]), separator: ';', escape: '');
            }

            fclose($out);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function modulo(CentroEstivo $centro, IscrizioneCentroEstivo $iscrizione): View
    {
        $periodi = $centro->periodi()->get();
        $occupati = DB::table('iscrizioni_centri_estivi_periodi')
            ->join('iscrizioni_centri_estivi', 'iscrizioni_centri_estivi.id', '=', 'iscrizioni_centri_estivi_periodi.iscrizione_id')
            ->whereIn('iscrizioni_centri_estivi_periodi.periodo_id', $periodi->modelKeys())
            ->where('iscrizioni_centri_estivi.stato', IscrizioneCentroEstivo::STATO_ATTIVA)
            ->when($iscrizione->exists, fn ($q) => $q->where('iscrizioni_centri_estivi.id', '!=', $iscrizione->id))
            ->groupBy('iscrizioni_centri_estivi_periodi.periodo_id')
            ->selectRaw('iscrizioni_centri_estivi_periodi.periodo_id, COUNT(*) as totale')
            ->pluck('totale', 'periodo_id');

        return view($iscrizione->exists ? 'centri-estivi.iscrizioni.edit' : 'centri-estivi.iscrizioni.create', [
            'centro' => $centro,
            'iscrizione' => $iscrizione,
            'periodi' => $periodi,
            'servizi' => $centro->servizi()->get(),
            'occupati' => $occupati,
        ]);
    }

    private function periodoRichiesto(Request $request, CentroEstivo $centro): ?PeriodoCentroEstivo
    {
        $id = $request->query('periodo');
        if (! is_string($id) || $id === '') {
            return null;
        }

        return $centro->periodi()->whereKey($id)->first();
    }

    private function delCentro(CentroEstivo $centro, IscrizioneCentroEstivo $iscrizione): void
    {
        abort_unless($iscrizione->centro_estivo_id === $centro->id, 404);
    }
}
