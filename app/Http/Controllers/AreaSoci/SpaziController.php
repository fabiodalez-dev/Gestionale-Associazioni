<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PrenotazioneSpazio;
use App\Models\Socio;
use App\Models\Spazio;
use App\Services\SpaziRisorse\PrenotazioneSoci;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Prenotazione degli spazi in area soci. */
class SpaziController extends Controller
{
    public function __construct(private readonly PrenotazioneSoci $soci) {}

    public function index(Request $request): View
    {
        $socio = $this->socio($request);
        $mie = PrenotazioneSpazio::query()->withoutGlobalScopes()->with(['spazio' => fn ($q) => $q->withoutGlobalScopes(), 'quota' => fn ($q) => $q->withoutGlobalScopes(['associazione', 'sede'])])
            ->where('socio_id', $socio->id)->where('al', '>=', $this->soci->adesso())->orderBy('dal')->get();

        return view('area-soci.spazi.index', [
            'spazi' => $this->soci->spazi($this->associazione($socio))->get(),
            'mie' => $mie,
            'annullabili' => $mie->filter(fn (PrenotazioneSpazio $p): bool => $this->soci->annullabile($p))->modelKeys(),
        ]);
    }

    public function show(Request $request, Spazio $spazio): View
    {
        $spazio = $this->prenotabile($request, $spazio);
        $oggi = $this->soci->adesso()->startOfDay();
        $ultimo = $oggi->addDays($spazio->soci_anticipo_giorni);
        $giorno = rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->query('settimana')), null, false) ?: $oggi;
        $lunedi = $giorno->max($oggi)->min($ultimo)->startOfWeek(CarbonImmutable::MONDAY);

        return view('area-soci.spazi.show', [
            'spazio' => $spazio,
            'giorni' => $this->soci->settimana($spazio, $lunedi),
            'prima' => $lunedi->gt($oggi) ? $lunedi->subWeek()->toDateString() : null,
            'dopo' => $lunedi->addWeek()->lte($ultimo) ? $lunedi->addWeek()->toDateString() : null,
            'attivo' => $this->socio($request)->isAttivo(),
        ]);
    }

    public function store(Request $request, Spazio $spazio): RedirectResponse
    {
        $spazio = $this->prenotabile($request, $spazio);
        $dati = $request->validate(['inizio' => ['required', 'date_format:Y-m-d H:i']], ['inizio.*' => 'Scegli un orario.']);
        $prenotazione = $this->soci->prenota($spazio, $this->socio($request), CarbonImmutable::createFromFormat('!Y-m-d H:i', $dati['inizio']));

        return redirect()->route('area-soci.spazi')->with('success', match (true) {
            $prenotazione->stato === PrenotazioneSpazio::STATO_IN_APPROVAZIONE => 'Richiesta inviata: l\'associazione ti risponde per email.',
            $prenotazione->paga_entro !== null => 'Prenotazione registrata. Paga entro il termine per tenere l\'orario.',
            default => 'Prenotazione confermata.',
        });
    }

    public function annulla(Request $request, PrenotazioneSpazio $prenotazione): RedirectResponse
    {
        abort_unless($prenotazione->socio_id === $this->socio($request)->id, 404);
        if (! $this->soci->annullabile($prenotazione)) {
            return back()->with('error', 'Il termine per annullare è passato: scrivi alla segreteria.');
        }
        $this->soci->annulla($prenotazione, PrenotazioneSpazio::STATO_ANNULLATA);

        return redirect()->route('area-soci.spazi')->with('success', 'Prenotazione annullata.');
    }

    private function prenotabile(Request $request, Spazio $spazio): Spazio
    {
        return $this->soci->spazi($this->associazione($this->socio($request)))->findOrFail($spazio->id);
    }

    private function associazione(Socio $socio): Associazione
    {
        return $socio->associazione ?? abort(404);
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }
}
