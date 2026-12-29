<?php

namespace App\Http\Controllers\EventiVita;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\EventiVita\SociLontani;
use App\Services\Rinnovi\TessereInScadenza;
use App\Settings\VitaSocialeSettings;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Soci che non si vedono da qualche mese: solo l'ultima data, e un modo per
 * segnare chi è già stato sentito. Spento finché l'associazione non lo accende.
 */
class SociLontaniController extends Controller
{
    use AuthorizesRequests;

    /**
     * Frase per l'informativa: quella predefinita la aggiunge da sola.
     *
     * @api usato dalle viste
     */
    public const INFORMATIVA = 'Elenco dei soci che non partecipano da qualche mese, con la sola data dell\'ultima partecipazione, per ricontattarli: legittimo interesse dell\'associazione a mantenere viva la partecipazione, art. 6.1.f GDPR. È possibile opporsi in ogni momento.';

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Socio::class);
        $associazione = $this->associazione($request);
        $attivo = SociLontani::attivo($associazione);
        $mesi = SociLontani::mesi($request->query('mesi')) ?? SociLontani::MESI_BASE;
        $contattati = $request->query('mostra') === 'contattati';
        $conTessere = Gate::allows('viewAny', Tessera::class);

        return view('eventi-vita.soci-lontani', [
            'attivo' => $attivo,
            'puoAccendere' => $this->puoAccendere($request),
            'testoProprio' => filled($associazione->privacy_policy_html),
            'mesi' => $mesi,
            'contattati' => $contattati,
            'conTessere' => $conTessere,
            'puoScrivere' => Gate::allows('send', EmailQueue::class),
            'soci' => $attivo ? $this->elenco($associazione, $mesi, $contattati, $conTessere)->paginate(50)->withQueryString() : null,
        ]);
    }

    /** Segna chi è stato sentito, o toglie il segno. */
    public function contattati(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->can('soci.update') || $request->user()?->isSuperAdmin(), 403);
        $associazione = $this->associazione($request);
        abort_unless(SociLontani::attivo($associazione), 404);
        $dati = $request->validate([
            'soci' => ['required', 'array', 'min:1', 'max:500'],
            'soci.*' => ['uuid'],
            'togli' => ['boolean'],
            'mesi' => ['nullable', Rule::in(SociLontani::MESI)],
        ], ['soci.required' => 'Scegli almeno un socio.']);
        $togli = $request->boolean('togli');
        // Il filtro per sede è nel modello. Il registro delle modifiche non serve: chi e quando sono già qui
        $quanti = Socio::query()->where('associazione_id', $associazione->id)->whereKey($dati['soci'])->toBase()
            ->update(['contattato_il' => $togli ? null : now(), 'contattato_da' => $togli ? null : $request->user()->nome_completo]);

        return redirect()->route('soci-lontani.index', array_filter(['mesi' => $dati['mesi'] ?? null, 'mostra' => $togli ? 'contattati' : null]))
            ->with('success', $togli ? 'Tolto il segno «contattato».' : ($quanti === 1 ? 'Un socio segnato come contattato.' : $quanti.' soci segnati come contattati.'));
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        abort_unless($this->puoAccendere($request), 403);
        $request->validate(['soci_lontani' => ['boolean']]);
        $acceso = $request->boolean('soci_lontani');
        $this->associazione($request)->impostazioni(VitaSocialeSettings::class)->aggiorna(['soci_lontani' => $acceso]);

        return redirect()->route('soci-lontani.index')->with('success', $acceso ? 'Elenco acceso.' : 'Elenco spento.');
    }

    /** @return Builder<Socio> */
    private function elenco(Associazione $associazione, int $mesi, bool $contattati, bool $conTessere): Builder
    {
        $soci = SociLontani::contattati(SociLontani::filtra(Socio::query()->where('soci.associazione_id', $associazione->id), $associazione->id, $mesi), $mesi, $contattati)
            ->select('soci.*', 'viste.ultima as ultima_partecipazione');
        if ($conTessere) {
            // Coperto anche dopo l'avviso di scadenza: gli altri sono da rinnovare, e vengono prima
            $entro = OraItaliana::adesso()->startOfDay()->addDays(TessereInScadenza::giorni($associazione))->toDateString();
            $soci->withExists(['tessere as tessera_a_posto' => fn (Builder $q) => $q->where('stato', Tessera::STATO_ATTIVA)->where('data_scadenza', '>', $entro)])->orderBy('tessera_a_posto');
        }

        return $soci->orderBy('ultima_partecipazione')->orderBy('soci.cognome')->orderBy('soci.nome')->orderBy('soci.id');
    }

    private function puoAccendere(Request $request): bool
    {
        $utente = $request->user();

        return $utente !== null && ($utente->isSuperAdmin() || ($utente->can('struttura.update') && PerimetroSedi::sediDi($utente) === null));
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}
