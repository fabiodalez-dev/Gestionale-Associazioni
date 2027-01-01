<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Economia\RimborsiSportivi;
use App\Services\RegistroAttivita\Annota;
use App\Settings\RimborsiSportiviSettings;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Rimborsi forfettari dei volontari sportivi: inserimento, elenco del trimestre, comunicazione al Registro. */
class RimborsiSportiviController extends Controller
{
    public function __construct(private readonly RimborsiSportivi $rimborsi) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', RimborsoSpese::class);
        [$anno, $trimestre] = $this->periodo($request);
        $impostazioni = $this->impostazioni();
        $righe = $this->rimborsi->delTrimestre($anno, $trimestre);
        $comunicata = $impostazioni->comunicati["{$anno}-{$trimestre}"] ?? null;

        return view('economia.rimborsi.sportivi', [
            'anno' => $anno,
            'trimestre' => $trimestre,
            'righe' => $righe,
            // L'elenco per il Registro ha tutti i nomi: serve chi vede tutte le sedi
            'tutte' => ! PerimetroSedi::limitato(),
            'impostazioni' => $impostazioni,
            'comunicato' => $comunicata === RimborsiSportivi::impronta($righe),
            'cambiato' => $comunicata !== null && $comunicata !== RimborsiSportivi::impronta($righe),
            'entro' => RimborsiSportivi::entro($anno, $trimestre),
            'daApprovare' => RimborsoSpese::query()->where('tipo', RimborsoSpese::TIPO_FORFETTARIO)->where('stato', RimborsoSpese::STATO_RICHIESTO)->count(),
            'soci' => Gate::allows('create', RimborsoSpese::class) ? Socio::query()->whereNotIn('stato', Socio::STATI_FUORI)->orderBy('cognome')->orderBy('nome')->get(['id', 'cognome', 'nome', 'numero_socio']) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', RimborsoSpese::class);
        $dati = $request->validate([
            'socio_id' => ['required', 'uuid'],
            'manifestazione' => ['required', 'string', 'max:180'],
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:'.RimborsiSportivi::LIMITE_MESE],
        ], ['importo.max' => 'Al massimo '.RimborsiSportivi::LIMITE_MESE.' € al mese per persona.'], ['socio_id' => 'volontario']);
        $socio = Socio::query()->whereNotIn('stato', Socio::STATI_FUORI)->findOrFail($dati['socio_id']);
        $rimborso = $this->rimborsi->registra($socio, $dati['manifestazione'], $dati['data'], (float) $dati['importo']);

        return redirect()->route('rimborsi.show', $rimborso)->with('success', 'Rimborso registrato: ora va approvato.');
    }

    public function impostazione(Request $request): RedirectResponse
    {
        Gate::authorize('create', RimborsoSpese::class);
        $this->impostazioni()->aggiorna($request->validate([
            'delibera' => ['nullable', 'string', 'max:200'],
            'attivita' => ['nullable', 'string', 'max:2000'],
        ]));

        return redirect()->route('rimborsi-sportivi.index')->with('success', 'Delibera salvata.');
    }

    public function comunicato(Request $request): RedirectResponse
    {
        Gate::authorize('create', RimborsoSpese::class);
        abort_if(PerimetroSedi::limitato(), 403);
        [$anno, $trimestre] = $this->periodo($request);
        $impostazioni = $this->impostazioni();
        $voce = "{$anno}-{$trimestre}";
        $comunicati = $impostazioni->comunicati;
        unset($comunicati[$voce]);
        if ($request->boolean('fatto')) {
            $comunicati[$voce] = RimborsiSportivi::impronta($this->rimborsi->delTrimestre($anno, $trimestre));
        }
        $impostazioni->aggiorna(['comunicati' => $comunicati]);

        return redirect()->route('rimborsi-sportivi.index', ['anno' => $anno, 'trimestre' => $trimestre])->with('success', 'Trimestre aggiornato.');
    }

    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', RimborsoSpese::class);
        // Il file ha i codici fiscali
        abort_if(PerimetroSedi::limitato() || $request->user()?->vedeRecapiti() !== true, 403);
        [$anno, $trimestre] = $this->periodo($request);
        $righe = $this->rimborsi->delTrimestre($anno, $trimestre);

        Annota::esportazione(RimborsoSpese::class, "Rimborsi sportivi {$anno}, trimestre {$trimestre}", count($righe));

        return response()->streamDownload(function () use ($righe): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Cognome', 'Nome', 'Codice fiscale', 'Manifestazione', 'Data', 'Importo', 'Pagato il'], ';', escape: '');
            foreach ($righe as $r) {
                fputcsv($out, CellaSicura::riga([$r->socio?->cognome, $r->socio?->nome, $r->socio?->codice_fiscale, $r->manifestazione, $r->data_manifestazione?->format('d/m/Y'), number_format((float) $r->totale, 2, ',', ''), $r->pagato_il?->format('d/m/Y')]), ';', escape: '');
            }
            fclose($out);
        }, "rimborsi-sportivi-{$anno}-T{$trimestre}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Trimestre chiesto, altrimenti quello appena finito: è quello da comunicare.
     *
     * @return array{0: int, 1: int}
     */
    private function periodo(Request $request): array
    {
        $dati = $request->validate(['anno' => ['nullable', 'integer', 'min:2023', 'max:'.(OraItaliana::oggi()->year + 1)], 'trimestre' => ['nullable', 'integer', 'between:1,4']]);
        $scorso = now('Europe/Rome')->startOfMonth()->subMonths(3);

        return [(int) ($dati['anno'] ?? $scorso->year), (int) ($dati['trimestre'] ?? $scorso->quarter)];
    }

    private function impostazioni(): RimborsiSportiviSettings
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'))->impostazioni(RimborsiSportiviSettings::class);
    }
}
