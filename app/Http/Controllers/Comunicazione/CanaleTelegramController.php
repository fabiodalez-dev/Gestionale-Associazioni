<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Mansione;
use App\Models\RaccoltaFondi;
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
 * Invio di una comunicazione, un evento, una raccolta fondi o una posizione di
 * volontariato sul canale Telegram: si vede il messaggio, poi si conferma. Non parte mai da solo.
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

    public function raccolta(RaccoltaFondi $raccolta): View|RedirectResponse
    {
        return $this->anteprima($raccolta);
    }

    public function mansione(Mansione $mansione): View|RedirectResponse
    {
        return $this->anteprima($mansione);
    }

    public function inviaRaccolta(Request $request, RaccoltaFondi $raccolta): RedirectResponse
    {
        return $this->invia($request, $raccolta, fn () => Annota::invio($raccolta, 'Canale Telegram: '.$raccolta->nome, 1));
    }

    public function inviaMansione(Request $request, Mansione $mansione): RedirectResponse
    {
        return $this->invia($request, $mansione, fn () => Annota::invio($mansione, 'Canale Telegram: '.$mansione->nome, 1));
    }

    private function anteprima(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): View|RedirectResponse
    {
        $associazione = $this->associazione($elemento);
        if (! CanaleTelegram::pubblicabile($elemento)) {
            return $this->nonPubblico($elemento);
        }
        ['testo' => $testo, 'didascalia' => $didascalia, 'immagine' => $immagine] = $messaggio = $this->messaggio($elemento, $associazione);

        return view('comunicazione.telegram', [
            'elemento' => $elemento,
            'testo' => $testo,
            'didascalia' => $didascalia,
            // Dentro la pagina: con il mini-sito spento l'indirizzo pubblico non risponde
            'immagine' => $immagine === null ? null : 'data:'.$immagine['tipo'].';base64,'.base64_encode($immagine['contenuto']),
            'versione' => $this->versione($elemento, $messaggio),
            'canale' => $associazione->impostazioni(TelegramSettings::class)->canale,
            'azione' => $this->rotta($elemento, 'invia'),
            'indietro' => $this->elenco($elemento),
        ]);
    }

    /** @param  Closure(): void  $annota  scrive l'invio nel registro */
    private function invia(Request $request, Annuncio|Evento|RaccoltaFondi|Mansione $elemento, Closure $annota): RedirectResponse
    {
        $associazione = $this->associazione($elemento);
        $request->validate(['versione' => ['required', 'string'], 'immagine' => ['boolean']]);

        // Due clic insieme: il secondo aspetta il primo, poi trova la versione cambiata
        return Cache::lock('telegram:'.$elemento->getKey(), 60)->block(40, function () use ($request, $elemento, $associazione, $annota): RedirectResponse {
            $elemento->refresh();
            if (! CanaleTelegram::pubblicabile($elemento)) {
                return $this->nonPubblico($elemento);
            }
            $messaggio = $this->messaggio($elemento, $associazione);
            // Anche se l'immagine nel frattempo è cambiata o non c'è più: si rivede l'anteprima
            if (! hash_equals($this->versione($elemento, $messaggio), (string) $request->input('versione'))) {
                return redirect($this->rotta($elemento, 'show'))->with('warning', 'Nel frattempo il messaggio è cambiato o un altro invio è già partito: guarda nel canale e ricontrolla prima di confermare.');
            }
            if ($elemento->telegram_inviato_at !== null) {
                $request->validate(['di_nuovo' => ['accepted']], ['di_nuovo.accepted' => 'Conferma che vuoi inviarlo di nuovo.']);
            }

            $conImmagine = $request->boolean('immagine') && $messaggio['immagine'] !== null;
            $errore = $this->telegram->invia($associazione->impostazioni(TelegramSettings::class), $conImmagine ? (string) $messaggio['didascalia'] : $messaggio['testo'], $conImmagine ? $messaggio['immagine'] : null);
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

    private function associazione(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): Associazione
    {
        Gate::authorize('update', $elemento);
        $associazione = Associazione::query()->findOrFail($elemento->associazione_id);
        abort_unless($associazione->impostazioni(TelegramSettings::class)->attivoEConfigurato(), 404);

        return $associazione;
    }

    /** @return array{testo: string, didascalia: string|null, immagine: array{contenuto: string, nome: string, tipo: string}|null} */
    private function messaggio(Annuncio|Evento|RaccoltaFondi|Mansione $elemento, Associazione $associazione): array
    {
        $didascalia = CanaleTelegram::didascalia($elemento, $associazione);

        return ['testo' => CanaleTelegram::testo($elemento, $associazione), 'didascalia' => $didascalia, 'immagine' => $didascalia === null ? null : $this->telegram->immagine($elemento)];
    }

    /**
     * Cambia con testo e immagine e con ogni invio, anche incerto: vale solo per l'anteprima appena vista.
     *
     * @param  array{testo: string, didascalia: string|null, immagine: array{contenuto: string, nome: string, tipo: string}|null}  $messaggio
     */
    private function versione(Annuncio|Evento|RaccoltaFondi|Mansione $elemento, array $messaggio): string
    {
        return hash('sha256', $messaggio['testo']."\n".hash('sha256', $messaggio['immagine']['contenuto'] ?? '')."\n".$elemento->telegram_inviato_at?->getTimestamp()."\n".Cache::get($this->incerto($elemento)));
    }

    private function incerto(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): string
    {
        return 'telegram-incerto:'.$elemento->getKey();
    }

    private function nonPubblico(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): RedirectResponse
    {
        return redirect($this->elenco($elemento))->with('error', match (true) {
            $elemento instanceof RaccoltaFondi => 'Sul canale vanno solo le raccolte con la pagina sul sito e non ancora finite.',
            $elemento instanceof Mansione => 'Sul canale vanno solo le posizioni che si vedono sul sito.',
            default => 'Sul canale vanno solo comunicazioni ed eventi pubblicati e aperti a tutti.',
        });
    }

    private function rotta(Annuncio|Evento|RaccoltaFondi|Mansione $elemento, string $azione): string
    {
        return route(match (true) {
            $elemento instanceof Annuncio => 'annunci',
            $elemento instanceof Evento => 'eventi',
            $elemento instanceof RaccoltaFondi => 'raccolte',
            default => 'mansioni',
        }.'.telegram.'.$azione, $elemento);
    }

    private function elenco(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): string
    {
        return match (true) {
            $elemento instanceof Annuncio => route('annunci.index'),
            $elemento instanceof Evento => route('eventi.index'),
            $elemento instanceof RaccoltaFondi => route('raccolte.show', $elemento),
            default => route('mansioni.index'),
        };
    }
}
