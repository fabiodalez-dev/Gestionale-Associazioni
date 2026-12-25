<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Mansione;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Settings\EnteSettings;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Valore delle ore di volontariato: tariffe e numeri per periodo, senza persone. */
class ValoreOreController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly ValoreVolontariato $valore) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Mansione::class);
        [$dal, $al] = $this->periodo($request);

        return view('volontari-turni.valore.index', [
            'dal' => $dal,
            'al' => $al,
            'riepilogo' => $this->valore->riepilogo($dal, $al),
            'mansioni' => Mansione::query()->orderBy('nome')->get(),
            'associazione' => $this->associazione(),
            'predefinita' => $this->associazione()->impostazioni(EnteSettings::class)->valore_ora_volontario,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Mansione::class);
        [$dal, $al] = $this->periodo($request);
        $riepilogo = $this->valore->riepilogo($dal, $al);

        return response()->streamDownload(function () use ($riepilogo): void {
            $file = fopen('php://output', 'w');
            if ($file === false) {
                return;
            }
            $numero = fn (float $n): string => number_format($n, 2, ',', '');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Raggruppamento', 'Nome', 'Ore', 'Valore', 'Ore senza tariffa'], ';', '"', '');
            foreach ($riepilogo['gruppi'] as $titolo => $righe) {
                foreach ($righe as $r) {
                    fputcsv($file, CellaSicura::riga([$titolo, $r['nome'], $numero($r['ore']), $numero($r['valore']), $numero($r['senza_tariffa'])]), ';', '"', '');
                }
            }
            $t = $riepilogo['totali'];
            fputcsv($file, ['Totale', '', $numero($t['ore']), $numero($t['valore']), $numero($t['senza_tariffa'])], ';', '"', '');
            fclose($file);
        }, "valore-ore-{$dal}-{$al}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Tariffe dell'associazione e delle mansioni: valgono per le ore registrate
     * da qui in poi, in tutte le sedi. Per questo le scrive chi gestisce le impostazioni.
     */
    public function tariffe(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', $this->associazione());
        $tariffa = ['nullable', 'decimal:0,2', 'min:0.01', 'max:999.99'];
        $dati = $request->validate(['predefinita' => $tariffa, 'mansioni' => ['array'], 'mansioni.*' => $tariffa], [], ['predefinita' => 'tariffa dell\'associazione', 'mansioni.*' => 'tariffa della mansione']);

        DB::transaction(function () use ($dati): void {
            $this->associazione()->impostazioni(EnteSettings::class)->aggiorna(['valore_ora_volontario' => $dati['predefinita'] ?? null]);
            foreach (Mansione::query()->whereKey(array_keys($dati['mansioni'] ?? []))->get() as $mansione) {
                $mansione->update(['valore_orario' => $dati['mansioni'][$mansione->id]]);
            }
        });

        return redirect()->route('valore-ore.index')->with('success', 'Tariffe salvate: valgono per le ore registrate da adesso.');
    }

    /** Ore registrate prima di scrivere le tariffe. */
    public function completa(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', $this->associazione());
        [$dal, $al] = $this->periodo($request);
        $numero = $this->valore->completa($this->associazione()->id, $dal, $al);

        return redirect()->route('valore-ore.index', ['dal' => $dal, 'al' => $al])
            ->with('success', $numero === 1 ? 'Tariffa assegnata a una registrazione.' : "Tariffa assegnata a {$numero} registrazioni.");
    }

    /** @return array{0: string, 1: string} periodo chiesto, di norma l'esercizio in corso */
    private function periodo(Request $request): array
    {
        $dati = $request->validate([
            'dal' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'required_with:al'],
            'al' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dal', 'before:2100-01-01', 'required_with:dal'],
        ]);
        $calendario = CalendarioEsercizi::per($this->associazione());

        return isset($dati['dal'], $dati['al']) ? [$dati['dal'], $dati['al']] : $calendario->giorni($calendario->corrente());
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
