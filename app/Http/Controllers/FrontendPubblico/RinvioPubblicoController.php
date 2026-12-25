<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Policies\PrenotazionePolicy;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * Risposta al rinvio dal link personale firmato dell'email, senza accesso.
 * La pagina non cambia nulla da sola: i controlli automatici della posta
 * aprono i link, quindi si risponde solo con il pulsante.
 */
class RinvioPubblicoController extends Controller
{
    public function __construct(private readonly PrenotazioneService $prenotazioni) {}

    /** Vale fino al termine e solo per questo rinvio: un secondo rinvio manda un link nuovo. */
    public static function url(Prenotazione $prenotazione, Evento $evento): string
    {
        return URL::temporarySignedRoute('pubblico.rinvio.show', $evento->rinvio_entro?->copy()->endOfDay() ?? now(), [
            'associazione' => $prenotazione->associazione?->slug,
            'prenotazione' => $prenotazione->id,
            'rinvio' => (int) $evento->rinviato_at?->getTimestamp(),
        ]);
    }

    public function show(Request $request, Associazione $associazione, string $prenotazione, int $rinvio): View
    {
        [$record, $evento] = $this->trova($associazione, $prenotazione, $rinvio);

        return view('pubblico.prenotazioni.rinvio', [
            'associazione' => $associazione,
            'prenotazione' => $record,
            'evento' => $evento,
            'aperto' => $this->prenotazioni->rispondeAlRinvio($record, $evento),
            // La rotta POST chiede la stessa firma
            'urlInvio' => $request->fullUrl(),
        ]);
    }

    public function store(Request $request, Associazione $associazione, string $prenotazione, int $rinvio): RedirectResponse
    {
        [$record, $evento, $account] = $this->trova($associazione, $prenotazione, $rinvio);
        $dati = $request->validate(['risposta' => ['required', 'in:'.Prenotazione::RINVIO_CONFERMA.','.Prenotazione::RINVIO_RINUNCIA]]);

        try {
            if ($dati['risposta'] === Prenotazione::RINVIO_CONFERMA) {
                $this->prenotazioni->confermaRinvio($record);
            } elseif ($this->prenotazioni->rispondeAlRinvio($record, $evento)) {
                $this->prenotazioni->annulla($record, $account);
            } else {
                throw PrenotazioneException::rinvioChiuso();
            }
        } catch (PrenotazioneException $e) {
            return redirect()->to($request->fullUrl())->with('error', $e->getMessage());
        }

        return redirect()->to($request->fullUrl())->with('success', __('Grazie, abbiamo registrato la tua risposta.'));
    }

    /** @return array{0: Prenotazione, 1: Evento, 2: Account} */
    private function trova(Associazione $associazione, string $id, int $rinvio): array
    {
        $prenotazione = Prenotazione::allTenants()->where('associazione_id', $associazione->id)
            ->with(['pagamenti', 'account' => fn ($q) => $q->withoutGlobalScope('associazione')])->findOrFail($id);
        $evento = Evento::allTenants()->where('associazione_id', $associazione->id)->findOrFail($prenotazione->evento_id);
        $account = $prenotazione->account;
        abort_unless($account instanceof Account && $account->attivo && $evento->rinviato_at?->getTimestamp() === $rinvio, 404);
        // Una tutela tolta nel frattempo toglie anche questo accesso
        abort_unless($prenotazione->socio_tutelato_id === null || app(PrenotazionePolicy::class)->view($account, $prenotazione), 404);

        return [$prenotazione, $evento, $account];
    }
}
