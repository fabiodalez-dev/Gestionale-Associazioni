<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Convenzione;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Convenzioni per i soci.
 */
class ConvenzioneController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', Convenzione::class);

        return view('comunicazione.convenzioni', ['convenzioni' => Convenzione::query()->orderBy('nome')->paginate(30)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Convenzione::class);

        Convenzione::create($this->valida($request));

        return redirect()->route('convenzioni.index')->with('success', 'Convenzione aggiunta.');
    }

    public function edit(Convenzione $convenzione): View
    {
        $this->authorize('update', $convenzione);

        return view('comunicazione.convenzione', ['convenzione' => $convenzione]);
    }

    public function update(Request $request, Convenzione $convenzione): RedirectResponse
    {
        $this->authorize('update', $convenzione);

        $convenzione->update($this->valida($request));

        return redirect()->route('convenzioni.index')->with('success', 'Convenzione salvata.');
    }

    public function destroy(Convenzione $convenzione): RedirectResponse
    {
        $this->authorize('delete', $convenzione);

        $convenzione->delete();

        return redirect()->route('convenzioni.index')->with('success', 'Convenzione eliminata.');
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        return ['sul_sito' => $request->boolean('sul_sito')] + $request->validate([
            'nome' => ['required', 'string', 'max:150'],
            'vantaggio' => ['required', 'string', 'max:255'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'contatto' => ['nullable', 'string', 'max:255'],
            'sito' => ['nullable', 'url:http,https', 'max:500'],
            'dal' => ['nullable', 'date_format:Y-m-d'],
            'al' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dal'],
        ]);
    }
}
