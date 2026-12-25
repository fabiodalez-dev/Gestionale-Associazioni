<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Models\CandidaturaVolontario;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use App\Services\VolontariTurni\CandidatureVolontari;
use App\Services\VolontariTurni\RegistroVolontari;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Candidature arrivate dalla pagina «Diventa volontario» del sito. */
class CandidaturaVolontarioController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CandidatureVolontari $candidature, private readonly RegistroVolontari $registro) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', CandidaturaVolontario::class);
        $stato = $request->string('stato')->toString();
        $stato = isset(CandidaturaVolontario::STATI[$stato]) ? $stato : null;

        return view('volontari-turni.candidature.index', [
            'candidature' => CandidaturaVolontario::query()
                ->when($stato !== null, fn ($q) => $q->where('stato', $stato), fn ($q) => $q->whereIn('stato', CandidaturaVolontario::APERTE))
                ->latest()->orderBy('id')->paginate(25)->withQueryString(),
            'conteggi' => CandidaturaVolontario::query()->toBase()->selectRaw('stato, COUNT(*) as n')->groupBy('stato')->pluck('n', 'stato'),
            'stato' => $stato,
        ]);
    }

    public function show(Request $request, CandidaturaVolontario $candidatura): View
    {
        $this->authorize('update', $candidatura);
        $scheda = $candidatura->aperta() ? $this->candidature->schedaEsistente($candidatura) : $candidatura->socio;

        $iscrizione = $candidatura->aperta() ? $this->candidature->iscrizioneAttiva($candidatura, $scheda) : null;

        return view('volontari-turni.candidature.show', [
            'candidatura' => $candidatura,
            'scheda' => $scheda,
            // Nome e numero solo se la scheda si può aprire da qui
            'schedaVisibile' => $scheda !== null && Socio::query()->whereKey($scheda->id)->exists(),
            'puoScheda' => $request->user()?->can($scheda === null ? 'create' : 'update', $scheda ?? Socio::class),
            // Che cosa c'è nel registro lo sa solo chi può leggerlo
            'iscrizione' => $iscrizione !== null && $request->user()?->can('view', $iscrizione) ? $iscrizione : null,
            'puoRegistro' => $request->user()?->can('create', VolontarioRegistro::class),
        ]);
    }

    /** Note, passaggio al colloquio o rifiuto. */
    public function update(Request $request, CandidaturaVolontario $candidatura): RedirectResponse
    {
        $this->authorize('update', $candidatura);
        $dati = $request->validate([
            'stato' => ['required', Rule::in([...CandidaturaVolontario::APERTE, CandidaturaVolontario::RIFIUTATA])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($candidatura, $dati): void {
            $attuale = CandidaturaVolontario::query()->lockForUpdate()->findOrFail($candidatura->id);
            if (! $attuale->aperta()) {
                throw ValidationException::withMessages(['candidatura' => 'Questa candidatura è già stata chiusa.']);
            }
            $attuale->update($dati + ['decisa_il' => $dati['stato'] === CandidaturaVolontario::RIFIUTATA ? now() : null]);
        });

        return redirect()->route('volontari.candidature.show', $candidatura)
            ->with('success', $dati['stato'] === CandidaturaVolontario::RIFIUTATA ? 'Candidatura rifiutata.' : 'Candidatura salvata.');
    }

    public function accogli(Request $request, CandidaturaVolontario $candidatura): RedirectResponse
    {
        $this->authorize('update', $candidatura);
        $conScheda = $request->boolean('scheda');
        $registro = null;
        if ($request->boolean('registro')) {
            $this->authorize('create', VolontarioRegistro::class);
            $request->merge(['nome' => $candidatura->nome, 'cognome' => $candidatura->cognome, 'nato_il' => $candidatura->data_nascita->toDateString()]);
            $scheda = $conScheda ? $this->candidature->schedaEsistente($candidatura) : null;
            if ($scheda !== null) {
                // Se manca un campo i dati della scheda tornano nel modulo: li vede solo chi può aprirla
                $this->candidature->controllaScheda($scheda);
                $this->registro->completa($request, $scheda);
            }
            $registro = $this->registro->valida($request);
        }
        $candidatura = $this->candidature->accogli($candidatura, $conScheda, $registro);

        return redirect()->route('volontari.candidature.show', $candidatura)->with('success', match (true) {
            $candidatura->socio?->stato === Socio::STATO_IN_ATTESA => 'Candidatura accolta. La scheda è «In Attesa»: attivala quando la persona entra tra i soci, così la trovi tra i volontari dei turni.',
            $candidatura->socio !== null => 'Candidatura accolta. La persona è tra i volontari.',
            default => 'Candidatura accolta. La persona è nel registro dei volontari.',
        });
    }

    public function destroy(CandidaturaVolontario $candidatura): RedirectResponse
    {
        $this->authorize('delete', $candidatura);
        $candidatura->delete();

        return redirect()->route('volontari.candidature.index')->with('success', 'Candidatura eliminata.');
    }
}
