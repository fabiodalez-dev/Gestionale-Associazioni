<?php

namespace App\Http\Controllers\ApiV1;

use App\Http\Controllers\Controller;
use App\Models\AzioneEsterna;
use App\Models\AzioneEsternaChiamata;
use App\Models\RichiestaIscrizione;
use App\Plugin\SociScelti;
use App\Services\ApiV1\AzioniEsterne;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Azioni esterne: gestione dei pulsanti, registro e invio.
 */
class AzioneEsternaController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', AzioneEsterna::class);

        return view('api-v1.azioni-esterne', [
            'azioni' => AzioneEsterna::query()->orderBy('nome')->get(),
            'chiamate' => AzioneEsternaChiamata::query()->with('utente')->latest()->paginate(25),
            'giorni' => AzioneEsternaChiamata::GIORNI,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', AzioneEsterna::class);

        $segreto = $this->nuovoSegreto();
        $azione = AzioneEsterna::create($this->valida($request) + ['segreto' => $segreto]);

        return redirect()->route('azioni-esterne.show', $azione)->with('segreto', $segreto);
    }

    public function show(AzioneEsterna $azione): View
    {
        $this->authorize('update', $azione);

        return view('api-v1.azione-esterna', ['azione' => $azione]);
    }

    public function update(Request $request, AzioneEsterna $azione): RedirectResponse
    {
        $this->authorize('update', $azione);

        // Per spegnerla basta togliere la spunta, anche se il dominio non esiste più
        $attivo = $request->boolean('attivo');
        $azione->update($this->valida($request, $attivo) + ['attivo' => $attivo]);

        return redirect()->route('azioni-esterne.show', $azione)->with('success', 'Azione salvata.');
    }

    public function destroy(AzioneEsterna $azione): RedirectResponse
    {
        $this->authorize('delete', $azione);

        $azione->delete();

        return redirect()->route('azioni-esterne.index')->with('success', 'Azione eliminata.');
    }

    public function segreto(AzioneEsterna $azione): RedirectResponse
    {
        $this->authorize('update', $azione);

        $segreto = $this->nuovoSegreto();
        $azione->update(['segreto' => $segreto]);

        return redirect()->route('azioni-esterne.show', $azione)->with('segreto', $segreto);
    }

    public function avvia(Request $request, AzioneEsterna $azione, AzioniEsterne $servizio): RedirectResponse
    {
        // Il permesso che serve dipende da dove si preme; un valore sbagliato si dice solo a chi può usarla
        $da = is_string($request->input('da')) ? $request->input('da') : '';
        $risorsa = isset(AzioneEsterna::RISORSE[$da]) ? $this->risorsa($request, $azione, $da) : null;
        $this->authorize('avvia', [$azione, $da, $risorsa]);

        if (! $azione->attivo) {
            return back()->with('error', "L'azione «{$azione->nome}» è spenta.");
        }
        if (! in_array($da, $azione->posizioni, true)) {
            throw ValidationException::withMessages(['da' => 'Questa azione non è disponibile da qui.']);
        }
        $soci = match (true) {
            $da === 'menu' => [],
            $risorsa instanceof RichiestaIscrizione => $risorsa->socio_id === null ? [] : [$risorsa->socio_id],
            $risorsa !== null => [],
            default => SociScelti::daRichiesta($request, $da === 'scheda' ? 1 : 500),
        };

        $lock = Cache::lock('azione-esterna:'.$azione->id.':'.$request->user()->id, 30);
        if (! $lock->get()) {
            return back()->with('warning', 'La richiesta di prima è ancora in corso: aspetta qualche secondo.');
        }
        try {
            $esito = $servizio->avvia($azione, $request->user(), $da, $soci, $risorsa);
        } finally {
            $lock->release();
        }

        // Messaggio e indirizzo del programma esterno non si salvano: possono contenere dati personali
        return redirect()->route('azioni-esterne.esito', $esito['chiamata'])->with('esito_azione', [
            'messaggio' => $esito['messaggio'],
            'link' => $esito['link'],
            'avviso' => $esito['avviso'],
            'ritorno' => match ($da) {
                'menu' => route('dashboard'),
                'scheda' => route('soci.show', $soci[0]),
                'evento' => route('eventi.index'),
                'iscrizione' => route('richieste-iscrizione.index'),
                'progetto' => route('progetti.show', $risorsa),
                default => route('soci.index'),
            },
        ]);
    }

    /** Con gli scope del modello (associazione e sedi di chi preme); una domanda già decisa non c'è più. */
    private function risorsa(Request $request, AzioneEsterna $azione, string $da): Model
    {
        $id = $request->validate(['risorsa_id' => ['required', 'uuid']])['risorsa_id'];
        $query = AzioneEsterna::RISORSE[$da]::query()->where('associazione_id', $azione->associazione_id);
        if ($da === 'iscrizione') {
            $query->where('stato', RichiestaIscrizione::STATO_IN_ATTESA);
        }

        return $query->findOrFail($id);
    }

    /** L'indirizzo esterno è un collegamento: dopo un POST la CSP blocca i reindirizzamenti verso fuori. */
    public function esito(Request $request, AzioneEsternaChiamata $chiamata): View
    {
        abort_unless($chiamata->utente_id === $request->user()->id, 404);

        return view('api-v1.azione-esterna-esito', [
            'chiamata' => $chiamata,
            'esito' => (array) session('esito_azione', []) + ['messaggio' => null, 'link' => null, 'avviso' => null, 'ritorno' => route('dashboard')],
        ]);
    }

    private function nuovoSegreto(): string
    {
        return 'azsec_'.Str::random(40);
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request, bool $attivo = true): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:60'],
            'icona' => ['required', 'string', Rule::in(array_keys(AzioneEsterna::ICONE))],
            'posizioni' => ['required', 'array', 'min:1'],
            'posizioni.*' => ['string', 'distinct', Rule::in(array_keys(AzioneEsterna::POSIZIONI))],
            'url' => ['required', 'url:https', 'max:500', function (string $campo, mixed $valore, \Closure $errore) use ($attivo): void {
                if ($attivo && ! WebhookInUscita::ammesso((string) $valore)) {
                    $errore('Serve un indirizzo pubblico, raggiungibile da internet.');
                }
            }],
        ], ['posizioni.required' => 'Scegli dove mostrare il pulsante.', 'url.url' => 'Serve un indirizzo che inizia con https://.'], ['url' => 'indirizzo', 'posizioni' => 'dove compare']);
    }
}
