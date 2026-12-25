<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\InvioTessere;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Services\Tessere\TesseraWallet;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invio delle tessere per email e apertura del link ricevuto.
 */
class InvioTesseraController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly InvioTessere $invio) {}

    public function una(Tessera $tessera): RedirectResponse
    {
        return $this->invia([$tessera->id]);
    }

    /** Le tessere scelte nell'elenco, oppure un blocco di quelle appena emesse. */
    public function piu(Request $request): RedirectResponse
    {
        $dati = $request->validate([
            'tessere' => ['required_without:lotto', 'array', 'min:1', 'max:'.InvioTessere::MASSIMO],
            'tessere.*' => ['uuid'],
            'lotto' => ['nullable', 'uuid'],
            'da' => ['nullable', 'integer', 'min:0'],
        ], ['tessere.required_without' => 'Scegli almeno una tessera.', 'tessere.max' => 'Puoi scegliere al massimo '.InvioTessere::MASSIMO.' tessere per volta.']);

        if (blank($dati['lotto'] ?? null)) {
            return $this->invia($dati['tessere']);
        }

        $da = (int) ($dati['da'] ?? 0);
        $emesse = $this->invio->emesse($this->associazione(), $dati['lotto']);
        $blocco = array_slice($emesse, $da, InvioTessere::MASSIMO);
        if ($blocco === []) {
            return back()->with('warning', 'L\'elenco delle tessere appena emesse non c\'è più: scegli le tessere dall\'elenco.');
        }
        $restano = count($emesse) - $da - count($blocco);

        return $this->invia(
            $blocco,
            $restano > 0 ? ['lotto' => $dati['lotto'], 'da' => $da + count($blocco), 'quante' => $restano] : null,
            ['lotto' => $dati['lotto'], 'da' => $da, 'quante' => count($emesse) - $da],
        );
    }

    /**
     * Link ricevuto per email. Vale la firma, non chi è collegato; tessera e
     * socio si ricontrollano a ogni apertura.
     */
    public function scarica(Request $request, TesseraPdfRenderer $pdf, TesseraWallet $wallet, string $tessera, string $socio, string $formato): Response
    {
        $trovata = $request->hasValidSignature() ? Tessera::senzaPerimetro($tessera) : null;
        if ($trovata === null || $trovata->socio_id !== $socio || $trovata->motivoNonInviabile() !== null) {
            return response()->view('tessere.verifica', ['stato' => 'link_non_valido', 'tessera' => null], 403);
        }

        $risposta = match ($formato) {
            'apple' => response($wallet->passApple($trovata) ?? abort(404), 200, ['Content-Type' => 'application/vnd.apple.pkpass', 'Content-Disposition' => 'attachment; filename="tessera.pkpass"']),
            'google' => redirect()->away($wallet->linkGoogle($trovata) ?? abort(404)),
            // Con un disegno in uso si manda quello, formato carta, come nell'area soci
            default => $pdf->render($trovata, $pdf->haDisegno($trovata->socio, $trovata->associazione) ? FormatoStampaTessera::CR80 : FormatoStampaTessera::A4),
        };
        $risposta->headers->set('Cache-Control', 'private, no-store');

        return $risposta;
    }

    /**
     * @param  list<string>  $ids
     * @param  array{lotto: string, da: int, quante: int}|null  $continua  le tessere appena emesse ancora da inviare
     * @param  array{lotto: string, da: int, quante: int}|null  $riprova  le stesse, se questo invio non può partire
     */
    private function invia(array $ids, ?array $continua = null, ?array $riprova = null): RedirectResponse
    {
        $tessere = Tessera::query()->whereIn('id', $ids)->with('socio')->get();
        if ($tessere->isEmpty()) {
            return back()->with('warning', 'Nessuna tessera da inviare.');
        }
        $tessere->each(fn (Tessera $tessera) => $this->authorize('update', $tessera));

        $associazione = $this->associazione();
        $impedimento = $this->invio->impedimento($associazione);
        if ($impedimento !== null) {
            return back()->with('danger', $impedimento)->with('tessere_emesse', $riprova);
        }

        return back()->with('esito_tessere', $this->invio->invia($associazione, $tessere))->with('tessere_emesse', $continua);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail(Tessera::currentAssociazioneId());
    }
}
