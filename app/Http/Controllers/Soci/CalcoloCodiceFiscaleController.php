<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Soci\CalcoloCodiceFiscale;
use App\Support\OraItaliana;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Codice fiscale dai dati scritti nel modulo (#211). In POST perché i dati
 * personali non finiscano negli indirizzi; niente si salva e la risposta
 * dipende solo dai dati inviati, mai dai soci presenti.
 */
class CalcoloCodiceFiscaleController extends Controller
{
    private const CAMPI = ['nome', 'cognome', 'data_nascita', 'sesso', 'luogo_nascita', 'provincia_nascita'];

    public function __construct(private readonly CalcoloCodiceFiscale $calcolo) {}

    /** Nel pannello data, sesso e luogo li confronta già soci.verifica-dati: qui restano nome e cognome. */
    public function pannello(Request $request): JsonResponse
    {
        // Serve a chi inserisce o modifica i soci; un socio vuoto basta alla regola sulla modifica
        abort_unless(Gate::any(['create', 'update'], new Socio), 403);

        $dati = $this->dati($request);

        return $this->risposta($request, $dati, array_intersect_key($dati, ['nome' => 1, 'cognome' => 1]));
    }

    public function pubblico(Request $request, Associazione $associazione): JsonResponse
    {
        abort_unless($associazione->iscrizioni()->iscrizioni_socio_aperte, 404);

        $dati = $this->dati($request);

        /** @var ?Account $account */
        $account = $request->user('account');

        if ($account === null) {
            return $this->risposta($request, $dati, $dati);
        }

        // Con un account il modulo non chiede il nome. Se chi si iscrive è
        // minorenne quel nome può essere del genitore: non si propone niente
        if ($this->minorenne($dati['data_nascita'])) {
            unset($dati['nome'], $dati['cognome']);

            return response()->json([
                'codice' => null,
                'motivo' => 'minorenne',
                'messaggio' => __('Per un minorenne scrivi il codice dalla tessera sanitaria: il nome del tuo account potrebbe essere quello del genitore.'),
                'controllo' => $this->calcolo->controlla($this->testo($request, 'codice_fiscale'), $dati),
            ]);
        }

        $dati = ['nome' => (string) $account->nome, 'cognome' => (string) $account->cognome] + $dati;

        return $this->risposta($request, $dati, $dati, __('Calcolato per :nome.', ['nome' => trim($account->nome.' '.$account->cognome)]));
    }

    /**
     * @param  array<string, string>  $dati
     * @param  array<string, string>  $daConfrontare
     */
    private function risposta(Request $request, array $dati, array $daConfrontare, string $nota = ''): JsonResponse
    {
        $scritto = $this->testo($request, 'codice_fiscale');
        $controllo = $this->calcolo->controlla($scritto, $daConfrontare);
        $esito = $this->calcolo->calcola($dati);

        if ($esito['codice'] !== null) {
            $esito['messaggio'] = trim(($scritto === ''
                ? $esito['messaggio']
                : __('Il codice calcolato dai dati è :codice. Quello che hai scritto resta com\'è.', ['codice' => $esito['codice']])).' '.$nota);
        }

        return response()->json($esito + ['controllo' => $controllo]);
    }

    /** @return array<string, string> */
    private function dati(Request $request): array
    {
        return array_combine(self::CAMPI, array_map(fn (string $campo) => $this->testo($request, $campo), self::CAMPI));
    }

    private function testo(Request $request, string $campo): string
    {
        $valore = $request->post($campo);

        return is_string($valore) ? mb_substr(trim($valore), 0, 100) : '';
    }

    private function minorenne(string $data): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $data) === 1 && $data > OraItaliana::giorno()->subYears(18)->toDateString();
    }
}
