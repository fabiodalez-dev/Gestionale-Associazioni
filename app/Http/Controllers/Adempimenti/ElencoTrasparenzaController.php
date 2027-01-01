<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ElencoTrasparenza;
use App\Models\Movimento;
use App\Models\VoceTrasparenza;
use App\Services\Economia\RendicontoPerCassa;
use App\Support\OraItaliana;
use App\Support\SoglieDiLegge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Contributi pubblici e compensi da mettere in Trasparenza. Si prepara
 * l'elenco dell'anno e va sul sito solo con una conferma; finché è
 * pubblicato non si modifica.
 */
class ElencoTrasparenzaController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ElencoTrasparenza::class);
        $anno = (int) ($request->validate(['anno' => ['nullable', 'integer', 'min:2018', 'max:'.OraItaliana::oggi()->year]])['anno'] ?? OraItaliana::oggi()->year - 1);
        $elenchi = ElencoTrasparenza::query()->with('voci.movimento')->where('anno', $anno)->get()->keyBy('tipo');
        $elenco = $elenchi->get(ElencoTrasparenza::CONTRIBUTI);
        $fuori = ElencoTrasparenza::contributiFuoriElenco($anno, $elenco);

        return view('adempimenti.trasparenza', [
            'anno' => $anno,
            'associazione' => $this->associazione(),
            'elenchi' => $elenchi,
            'fuori' => $fuori,
            'totaleContributi' => ($elenco?->totaleAttuale() ?? 0.0) + (float) $fuori->sum(fn (Movimento $m) => (float) $m->importo),
            'entrate' => (new RendicontoPerCassa($anno))->entrate($anno),
            'sogliaCompensi' => SoglieDiLegge::COMPENSI_PUBBLICATI,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $contributi = $request->input('tipo') === ElencoTrasparenza::CONTRIBUTI;
        $codice = $request->input('codice_fiscale');
        if (is_string($codice)) {
            $request->merge(['codice_fiscale' => strtoupper((string) preg_replace('/\s+/', '', $codice)) ?: null]);
        }
        $dati = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(ElencoTrasparenza::TIPI))],
            'anno' => ['required', 'integer', 'min:2018', 'max:'.OraItaliana::oggi()->year],
            'soggetto' => ['required', 'string', 'max:200'],
            'codice_fiscale' => ['nullable', Rule::prohibitedIf(! $contributi), 'string', 'max:16', 'regex:/^[A-Za-z0-9]+$/'],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            // Conta l'anno di incasso, non quello di competenza
            'incassato_il' => [$contributi ? 'required' : 'nullable', 'date', 'after_or_equal:'.$request->integer('anno').'-01-01', 'before_or_equal:'.$request->integer('anno').'-12-31'],
            'causale' => ['required', 'string', 'max:500'],
            'movimento_id' => ['nullable', 'uuid', Rule::prohibitedIf(! $contributi)],
        ], [], ['incassato_il' => 'data di incasso', 'soggetto' => $contributi ? 'ente' : 'carica o persona']);

        $this->sulElenco($dati['tipo'], (int) $dati['anno'], function (ElencoTrasparenza $elenco) use ($dati): void {
            if (filled($dati['movimento_id'] ?? null) && ! ElencoTrasparenza::contributiFuoriElenco($elenco->anno, $elenco)->contains('id', $dati['movimento_id'])) {
                throw ValidationException::withMessages(['movimento_id' => 'Questo movimento è già nell\'elenco o non è un contributo pubblico dell\'anno.']);
            }
            $elenco->voci()->create(['associazione_id' => $elenco->associazione_id] + collect($dati)->except(['tipo', 'anno'])->all());
        });

        return $this->ritorno((int) $dati['anno'])->with('success', 'Voce aggiunta.');
    }

    public function destroy(VoceTrasparenza $voce): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $elenco = $voce->elenco()->firstOrFail();
        $this->sulElenco($elenco->tipo, $elenco->anno, fn () => $voce->delete());

        return $this->ritorno($elenco->anno)->with('success', 'Voce tolta.');
    }

    public function pubblica(Request $request, ElencoTrasparenza $elenco): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        // Chi non ha il sito qui può averli pubblicati altrove: il proprio sito, la rete associativa, una pagina social
        $esterno = $request->validate([
            'conferma' => ['accepted'],
            'indirizzo_esterno' => ['nullable', 'url:http,https', 'max:300'],
        ], ['conferma.accepted' => 'Conferma che questi dati possono essere letti da chiunque.'])['indirizzo_esterno'] ?? null;
        if ($esterno === null && ! $this->associazione()->frontend_pubblico_attivo) {
            throw ValidationException::withMessages(['indirizzo_esterno' => 'Il sito pubblico è spento: attivalo nei dati dell\'associazione oppure scrivi dove hai pubblicato l\'elenco.']);
        }
        $this->sulElenco($elenco->tipo, $elenco->anno, function (ElencoTrasparenza $elenco) use ($request, $esterno): void {
            if (! $elenco->voci()->exists()) {
                throw ValidationException::withMessages(['conferma' => 'L\'elenco è vuoto.']);
            }
            $elenco->update(['pubblicato_il' => now(), 'pubblicato_da' => $request->user()?->id, 'indirizzo_esterno' => $esterno]);
        });

        return $this->ritorno($elenco->anno)->with('success', $esterno === null ? 'Elenco pubblicato in Trasparenza.' : 'Elenco segnato come pubblicato.');
    }

    public function ritira(ElencoTrasparenza $elenco): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $elenco->update(['pubblicato_il' => null, 'pubblicato_da' => null, 'indirizzo_esterno' => null]);

        return $this->ritorno($elenco->anno)->with('success', 'Elenco non più pubblicato: ora puoi modificarlo.');
    }

    /**
     * Agisce sull'elenco dell'anno, bloccato e non pubblicato.
     *
     * @param  callable(ElencoTrasparenza): mixed  $azione
     */
    private function sulElenco(string $tipo, int $anno, callable $azione): void
    {
        DB::transaction(function () use ($tipo, $anno, $azione): void {
            $chiave = ['associazione_id' => $this->associazione()->id, 'tipo' => $tipo, 'anno' => $anno];
            ElencoTrasparenza::query()->firstOrCreate($chiave);
            $elenco = ElencoTrasparenza::query()->where($chiave)->lockForUpdate()->firstOrFail();
            if ($elenco->pubblicato_il !== null) {
                throw ValidationException::withMessages(['elenco' => 'L\'elenco è pubblicato: toglilo prima di modificarlo.']);
            }
            $azione($elenco);
        });
    }

    private function ritorno(int $anno): RedirectResponse
    {
        return redirect()->route('elenchi-trasparenza.index', ['anno' => $anno]);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
