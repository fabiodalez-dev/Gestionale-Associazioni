<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Services\Comunicazione\CanaleTelegram;
use App\Services\RegistroAttivita\Annota;
use App\Settings\TelegramSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Invio di una comunicazione o di un evento sul canale Telegram: si vede
 * il testo, poi si conferma. Non parte mai da solo.
 */
class CanaleTelegramController extends Controller
{
    public function __construct(private readonly CanaleTelegram $telegram) {}

    public function annuncio(Annuncio $annuncio): View|RedirectResponse
    {
        return $this->anteprima($annuncio);
    }

    public function evento(Evento $evento): View|RedirectResponse
    {
        return $this->anteprima($evento);
    }

    public function inviaAnnuncio(Request $request, Annuncio $annuncio): RedirectResponse
    {
        return $this->invia($request, $annuncio, fn () => Annota::invio($annuncio, 'Canale Telegram: '.$annuncio->titolo, 1));
    }

    public function inviaEvento(Request $request, Evento $evento): RedirectResponse
    {
        return $this->invia($request, $evento, fn () => Annota::invio($evento, 'Canale Telegram: '.$evento->titolo, 1));
    }

    private function anteprima(Annuncio|Evento $elemento): View|RedirectResponse
    {
        $associazione = $this->associazione($elemento);
        if (! CanaleTelegram::pubblicabile($elemento)) {
            return $this->nonPubblico($elemento);
        }
        $testo = CanaleTelegram::testo($elemento, $associazione);

        return view('comunicazione.telegram', [
            'elemento' => $elemento,
            'testo' => $testo,
            'versione' => $this->versione($elemento, $testo),
            'canale' => $associazione->impostazioni(TelegramSettings::class)->canale,
            'azione' => $this->rotta($elemento, 'invia'),
            'indietro' => $this->elenco($elemento),
        ]);
    }

    /** @param  Closure(): void  $annota  scrive l'invio nel registro */
    private function invia(Request $request, Annuncio|Evento $elemento, Closure $annota): RedirectResponse
    {
        $associazione = $this->associazione($elemento);
        $request->validate(['versione' => ['required', 'string']]);

        // Due clic insieme: il secondo aspetta il primo, poi trova la versione cambiata
        return Cache::lock('telegram:'.$elemento->getKey(), 30)->block(15, function () use ($request, $elemento, $associazione, $annota): RedirectResponse {
            $elemento->refresh();
            if (! CanaleTelegram::pubblicabile($elemento)) {
                return $this->nonPubblico($elemento);
            }
            $testo = CanaleTelegram::testo($elemento, $associazione);
            if (! hash_equals($this->versione($elemento, $testo), (string) $request->input('versione'))) {
                return redirect($this->rotta($elemento, 'show'))->with('warning', 'Nel frattempo il messaggio è cambiato o un altro invio è già partito: guarda nel canale e ricontrolla prima di confermare.');
            }
            if ($elemento->telegram_inviato_at !== null) {
                $request->validate(['di_nuovo' => ['accepted']], ['di_nuovo.accepted' => 'Conferma che vuoi inviarlo di nuovo.']);
            }

            $errore = $this->telegram->invia($associazione->impostazioni(TelegramSettings::class), $testo);
            if ($errore !== null) {
                if ($errore === CanaleTelegram::INCERTO) {
                    // Può essere arrivato: chi aveva già premuto deve rivedere l'anteprima
                    Cache::put($this->incerto($elemento), Str::random(16), now()->addDay());
                }

                return redirect($this->rotta($elemento, 'show'))->with('error', $errore);
            }

            // Senza eventi del modello: l'invio non è una modifica da sincronizzare altrove
            $elemento->timestamps = false;
            $elemento->forceFill(['telegram_inviato_at' => now()])->saveQuietly();
            $annota();

            return redirect($this->elenco($elemento))->with('success', 'Messaggio inviato sul canale Telegram.');
        });
    }

    private function associazione(Annuncio|Evento $elemento): Associazione
    {
        Gate::authorize('update', $elemento);
        $associazione = Associazione::query()->findOrFail($elemento->associazione_id);
        abort_unless($associazione->impostazioni(TelegramSettings::class)->attivoEConfigurato(), 404);

        return $associazione;
    }

    /** Cambia con il testo e con ogni invio, anche incerto: vale solo per l'anteprima appena vista. */
    private function versione(Annuncio|Evento $elemento, string $testo): string
    {
        return hash('sha256', $testo."\n".$elemento->telegram_inviato_at?->getTimestamp()."\n".Cache::get($this->incerto($elemento)));
    }

    private function incerto(Annuncio|Evento $elemento): string
    {
        return 'telegram-incerto:'.$elemento->getKey();
    }

    private function nonPubblico(Annuncio|Evento $elemento): RedirectResponse
    {
        return redirect($this->elenco($elemento))->with('error', 'Sul canale vanno solo comunicazioni ed eventi pubblicati e aperti a tutti.');
    }

    private function rotta(Annuncio|Evento $elemento, string $azione): string
    {
        return route(($elemento instanceof Annuncio ? 'annunci' : 'eventi').'.telegram.'.$azione, $elemento);
    }

    private function elenco(Annuncio|Evento $elemento): string
    {
        return route($elemento instanceof Annuncio ? 'annunci.index' : 'eventi.index');
    }
}
