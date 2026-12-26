<?php

namespace App\Http\Controllers\ApiV1;

use App\Http\Controllers\Controller;
use App\Models\AzioneEsterna;
use App\Models\AzioneEsternaChiamata;
use App\Plugin\SociScelti;
use App\Services\ApiV1\AzioniEsterne;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
        $this->authorize('avvia', $azione);

        if (! $azione->attivo) {
            return back()->with('error', "L'azione «{$azione->nome}» è spenta.");
        }

        $da = $request->validate(['da' => ['required', 'string', Rule::in($azione->posizioni)]], ['da.in' => 'Questa azione non è disponibile da qui.'])['da'];
        $soci = $da === 'menu' ? [] : SociScelti::daRichiesta($request, $da === 'scheda' ? 1 : 500);

        $lock = Cache::lock('azione-esterna:'.$azione->id.':'.$request->user()->id, 30);
        if (! $lock->get()) {
            return back()->with('warning', 'La richiesta di prima è ancora in corso: aspetta qualche secondo.');
        }
        try {
            $esito = $servizio->avvia($azione, $request->user(), $da, $soci);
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
                default => route('soci.index'),
            },
        ]);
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
                if ($attivo && WebhookInUscita::indirizzi((string) $valore) === null) {
                    $errore('Serve un indirizzo pubblico, raggiungibile da internet.');
                }
            }],
        ], ['posizioni.required' => 'Scegli dove mostrare il pulsante.', 'url.url' => 'Serve un indirizzo che inizia con https://.'], ['url' => 'indirizzo', 'posizioni' => 'dove compare']);
    }
}
