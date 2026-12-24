<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\RichiestaInteressato;
use App\Models\Socio;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Registro delle richieste delle persone sui loro dati. */
class RichiestaInteressatoController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', RichiestaInteressato::class);

        return view('adempimenti.richieste-interessati', [
            'richieste' => RichiestaInteressato::query()->orderByRaw('chiusa_il is not null')->orderByDesc('ricevuta_il')->paginate(50),
            'soci' => $this->soci(),
        ]);
    }

    public function edit(RichiestaInteressato $richiesta): View
    {
        $this->authorize('update', $richiesta);

        return view('adempimenti.richiesta-interessato', ['richiesta' => $richiesta->load('socio'), 'soci' => $this->soci($richiesta->socio_id)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', RichiestaInteressato::class);
        $richiesta = RichiestaInteressato::create($this->valida($request));

        return redirect()->route('privacy-registri.richieste.edit', $richiesta)->with('success', 'Richiesta registrata: rispondi entro il '.$richiesta->termine()->format('d/m/Y').'.');
    }

    public function update(Request $request, RichiestaInteressato $richiesta): RedirectResponse
    {
        $this->authorize('update', $richiesta);
        $richiesta->update($this->valida($request, $richiesta));

        return redirect()->route('privacy-registri.richieste')->with('success', 'Richiesta salvata.');
    }

    public function destroy(RichiestaInteressato $richiesta): RedirectResponse
    {
        $this->authorize('delete', $richiesta);
        $richiesta->delete();

        return redirect()->route('privacy-registri.richieste')->with('success', 'Richiesta eliminata dal registro.');
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, ?RichiestaInteressato $richiesta = null): array
    {
        $oggi = 'before_or_equal:'.now('Europe/Rome')->toDateString();
        $dati = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(RichiestaInteressato::TIPI))],
            'richiedente' => ['required', 'string', 'max:200'],
            'contatto' => ['nullable', 'string', 'max:255'],
            'socio_id' => ['nullable', 'uuid'],
            'dettagli' => ['nullable', 'string', 'max:5000'],
            'ricevuta_il' => ['required', 'date_format:Y-m-d', $oggi],
            'prorogata_il' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:ricevuta_il', $oggi],
            'proroga_motivo' => ['nullable', 'string', 'max:1000', 'required_with:prorogata_il'],
            'chiusa_il' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:ricevuta_il', $oggi, 'required_with:esito'],
            'esito' => ['nullable', Rule::in(array_keys(RichiestaInteressato::ESITI)), 'required_with:chiusa_il'],
            'risposta' => ['nullable', 'string', 'max:5000', 'required_if:esito,respinta,in_parte'],
            'limitazione_finita_il' => ['exclude_unless:tipo,limitazione', 'exclude_without:chiusa_il', 'nullable', 'date_format:Y-m-d', 'after_or_equal:chiusa_il', $oggi],
        ], [
            'proroga_motivo.required_with' => 'Scrivi il motivo della proroga: va comunicato a chi ha fatto la richiesta.',
            'risposta.required_if' => 'Scrivi perché la richiesta non è accolta del tutto.',
        ], ['ricevuta_il' => 'data della richiesta', 'prorogata_il' => 'data dell\'avviso di proroga', 'chiusa_il' => 'data della risposta', 'limitazione_finita_il' => 'data di fine della limitazione', 'socio_id' => 'socio']);

        if (filled($dati['prorogata_il'] ?? null) && $dati['prorogata_il'] > RichiestaInteressato::primoTermine(CarbonImmutable::parse($dati['ricevuta_il']))->toDateString()) {
            throw ValidationException::withMessages(['prorogata_il' => 'La proroga vale solo se avvisi entro un mese dalla richiesta.']);
        }
        // Un socio non più visibile resta com'è: si controlla solo se cambia
        if (filled($dati['socio_id'] ?? null) && $dati['socio_id'] !== $richiesta?->socio_id && ($dati['socio_id'] = $this->socio($dati['socio_id'])) === null) {
            throw ValidationException::withMessages(['socio_id' => 'Socio non trovato.']);
        }

        return $dati + ['limitazione_finita_il' => null];
    }

    private function socio(string $id): ?string
    {
        return Gate::allows('viewAny', Socio::class) ? Socio::query()->whereKey($id)->value('id') : null;
    }

    /**
     * Soci tra cui scegliere, con quello già collegato anche se è nel cestino.
     *
     * @return array<string, string>
     */
    private function soci(?string $collegato = null): array
    {
        return Gate::denies('viewAny', Socio::class) ? [] : Socio::query()->withTrashed()
            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->orWhere('id', $collegato))
            ->orderBy('cognome')->orderBy('nome')->get(['id', 'nome', 'cognome', 'numero_socio'])
            ->mapWithKeys(fn (Socio $s): array => [$s->id => $s->cognome.' '.$s->nome.' (n. '.$s->numero_socio.')'])->all();
    }
}
