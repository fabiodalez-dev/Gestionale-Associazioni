<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Controller;
use App\Models\Attrezzatura;
use App\Models\Progetto;
use App\Models\Socio;
use App\Models\ViaggioMezzo;
use App\Services\SpaziRisorse\ViaggiMezzi;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Mezzi dell'inventario: targa, chilometri e fogli di viaggio. */
class MezzoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly ViaggiMezzi $viaggi) {}

    public function index(): View
    {
        $this->authorize('viewAny', Attrezzatura::class);

        return view('spazi-risorse.mezzi.index', [
            'mezzi' => Attrezzatura::query()->where('mezzo', true)->with('viaggioAperto.socio')
                ->withExists(['prestiti as in_prestito' => fn (Builder $q) => $q->withoutGlobalScope('sede')->whereNull('restituito_at')->whereDate('dal', '<=', OraItaliana::adesso()->toDateString())])->orderBy('nome')->paginate(25),
        ]);
    }

    public function show(Request $request, Attrezzatura $attrezzatura): View
    {
        $this->authorize('view', $attrezzatura);
        abort_unless($attrezzatura->mezzo || $attrezzatura->viaggi()->exists(), 404);
        $aperto = $attrezzatura->viaggioAperto()->with(['socio', 'progetto'])->first();
        $inPrestito = $attrezzatura->inPrestitoOra();
        $parte = $aperto === null && $attrezzatura->mezzo && ! $attrezzatura->fermo() && ! $inPrestito && $request->user()?->can('create', ViaggioMezzo::class);

        return view('spazi-risorse.mezzi.show', [
            'mezzo' => $attrezzatura,
            'aperto' => $aperto,
            'inPrestito' => $inPrestito,
            'parte' => $parte,
            'viaggi' => $attrezzatura->viaggi()->whereNotNull('rientrato_il')->with(['socio', 'progetto'])->paginate(25),
            'soci' => $parte ? $this->autisti()->orderBy('cognome')->orderBy('nome')->get(['id', 'cognome', 'nome']) : collect(),
            'progetti' => $parte && $request->user()->can('viewAny', Progetto::class) ? Progetto::query()->attivi()->orderBy('nome')->get(['id', 'nome']) : collect(),
            'adesso' => now('Europe/Rome')->format('Y-m-d\TH:i'),
        ]);
    }

    /** Dice se il bene è un mezzo, con targa e chilometri. */
    public function update(Request $request, Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('update', $attrezzatura);
        $request->merge(['targa' => $request->filled('targa') ? mb_strtoupper((string) preg_replace('/\s+/', '', (string) $request->input('targa'))) : null]);
        $dati = $request->validate([
            'mezzo' => ['required', 'boolean'],
            'targa' => ['nullable', 'string', 'max:15', Rule::unique((new Attrezzatura)->getTable(), 'targa')
                ->where('associazione_id', $attrezzatura->associazione_id)->ignore($attrezzatura->id)],
            'chilometri' => ['nullable', 'integer', 'between:0,9999999'],
        ]);
        $this->viaggi->aggiornaMezzo($attrezzatura, ['mezzo' => $request->boolean('mezzo')] + $dati);

        return redirect()->route('attrezzature.show', $attrezzatura)->with('success', 'Dati del mezzo salvati.');
    }

    public function parte(Request $request, Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('create', ViaggioMezzo::class);
        $dati = $request->validate([
            'socio_id' => ['nullable', 'uuid', function (string $campo, mixed $valore, Closure $errore): void {
                if (! $this->autisti()->whereKey($valore)->exists()) {
                    $errore('Scegli un socio dell\'elenco.');
                }
            }],
            'autista' => ['nullable', 'required_without:socio_id', 'string', 'max:150'],
            'progetto_id' => ['nullable', 'uuid', Rule::exists((new Progetto)->getTable(), 'id')->where('associazione_id', $attrezzatura->associazione_id)],
            'motivo' => ['required', 'string', 'max:255'],
            'partito_il' => $this->quando(),
            'km_partenza' => ['required', 'integer', 'between:0,9999999'],
        ], ['autista.required_without' => 'Scegli il socio che guida o scrivi il nome.'], ['partito_il' => 'partenza', 'km_partenza' => 'chilometri alla partenza', 'progetto_id' => 'progetto']);
        $this->viaggi->parte($attrezzatura, $dati);

        return $this->foglio($attrezzatura->id, 'Partenza registrata. Al rientro torna qui e scrivi i chilometri.');
    }

    public function rientra(Request $request, ViaggioMezzo $viaggio): RedirectResponse
    {
        $this->authorize('update', $viaggio);
        $dati = $request->validate([
            'rientrato_il' => $this->quando(),
            'km_rientro' => ['required', 'integer', 'between:0,9999999'],
        ], [], ['rientrato_il' => 'rientro', 'km_rientro' => 'chilometri al rientro']);
        $this->viaggi->rientra($viaggio, $dati);

        return $this->foglio($viaggio->attrezzatura_id, 'Rientro registrato.');
    }

    public function elimina(ViaggioMezzo $viaggio): RedirectResponse
    {
        $this->authorize('delete', $viaggio);
        $this->viaggi->elimina($viaggio);

        return $this->foglio($viaggio->attrezzatura_id, 'Viaggio eliminato.');
    }

    /** @return list<string> */
    private function quando(): array
    {
        return ['required', 'date_format:Y-m-d\TH:i', 'after:2000-01-01', 'before_or_equal:'.now('Europe/Rome')->format('Y-m-d\TH:i')];
    }

    /** @return Builder<Socio> */
    private function autisti(): Builder
    {
        return Socio::query()->whereNotIn('stato', Socio::STATI_CESSATI);
    }

    private function foglio(string $mezzoId, string $messaggio): RedirectResponse
    {
        // Senza più viaggi un bene che non è un mezzo non ha una pagina
        $rotta = Attrezzatura::query()->whereKey($mezzoId)->where('mezzo', true)->exists() ? 'mezzi.show' : 'attrezzature.show';

        return redirect()->route($rotta, $mezzoId)->with('success', $messaggio);
    }
}
