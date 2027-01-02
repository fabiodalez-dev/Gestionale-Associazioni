<?php

namespace App\Services\Accesso;

use App\Models\SessioneStaff;
use App\Models\Utente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «Solo SSO» (#306): gli operatori entrano solo con Google o con il provider
 * OpenID Connect. Riguarda il pannello, non l'area soci né gli account del sito.
 *
 * Se nessun servizio è attivo la password non torna valida: si riapre solo dal
 * server, con AUTH_SOLO_SSO=false o `admin:recupera-accesso --disattiva-solo-sso`.
 */
class SoloSso
{
    /** Chiave nella sessione: chi è passato da un servizio esterno. */
    public const SESSIONE = 'entrato_con_servizio';

    /** Chiave nella sessione: il servizio usato e com'era configurato. */
    private const PROVATO = 'servizio_provato';

    /** Variabili del .env che decidono chi può entrare, con la loro configurazione. */
    private const VARIABILI = [
        'AUTH_SOLO_SSO' => 'sicurezza.solo_sso',
        'GOOGLE_LOGIN_CLIENT_ID' => 'services.google.client_id',
        'GOOGLE_LOGIN_CLIENT_SECRET' => 'services.google.client_secret',
        'GOOGLE_LOGIN_DOMAINS' => 'services.google.domini',
        'OIDC_LOGIN_ISSUER' => 'services.oidc.issuer',
        'OIDC_LOGIN_CLIENT_ID' => 'services.oidc.client_id',
        'OIDC_LOGIN_CLIENT_SECRET' => 'services.oidc.client_secret',
        'OIDC_LOGIN_SCOPES' => 'services.oidc.scope',
        'OIDC_LOGIN_GROUPS' => 'services.oidc.gruppi',
        'OIDC_LOGIN_GROUPS_CLAIM' => 'services.oidc.dichiarazione_gruppi',
    ];

    public function __construct(private readonly AccessiEsterni $accessi, private readonly SenzaPassword $senzaPassword) {}

    public static function attivo(): bool
    {
        return (bool) config('sicurezza.solo_sso');
    }

    /**
     * Il servizio a cui la pagina di accesso va da sola, se l'installazione lo
     * vuole e non c'è da scegliere. Null anche quando c'è qualcosa da leggere, o
     * dopo un'uscita: chi esce rientrerebbe subito con la sessione del provider.
     */
    public function diretto(Request $request): ?AccessoEsterno
    {
        if (! self::vaDiretto() || $request->query() !== [] || ($request->hasSession() && $request->session()->get('_flash.old', []) !== [])) {
            return null;
        }
        $attivi = $this->accessi->attivi();

        return count($attivi) === 1 ? $attivi[0] : null;
    }

    public static function vaDiretto(): bool
    {
        return self::attivo() && (bool) config('sicurezza.solo_sso_diretto');
    }

    /** Perché la password non vale, e come si entra. */
    public function messaggio(): string
    {
        $nomi = array_map(fn (AccessoEsterno $a): string => $a->nome(), $this->accessi->attivi());

        return $nomi === []
            ? 'L\'accesso con password è spento e al momento nessun altro servizio è attivo: avvisa chi gestisce il server.'
            : 'L\'accesso con password è spento: entra con '.implode(' o ', $nomi).'.';
    }

    public function segna(Request $request, Utente $utente, AccessoEsterno $servizio): void
    {
        $request->session()->put([
            self::SESSIONE => $utente->id,
            self::PROVATO => ['utente' => $utente->id, 'servizio' => $servizio->sigla()] + $servizio->configurazione(),
        ]);
    }

    /**
     * Il servizio con cui provare la conferma dell'identità prima di accendere;
     * null se la prova è appena stata fatta o se non ce n'è uno che la fa. Un
     * provider che non manda «auth_time» lascerebbe bloccati backup ed esportazioni.
     */
    public function daProvare(Request $request, Utente $utente): ?AccessoEsterno
    {
        return $this->senzaPassword->accessoRifatto($request, $utente)
            ? null
            : array_find($this->accessi->attivi(), fn (AccessoEsterno $a): bool => $a->chiedeDiNuovoLAccesso() && $a->vale($utente));
    }

    /** Se in questa sessione è entrato con un servizio che da allora non è cambiato. */
    private function provato(Request $request, Utente $utente): bool
    {
        $prova = $request->session()->get(self::PROVATO);

        return is_array($prova) && $prova['utente'] === $utente->id && array_any(
            $this->accessi->attivi(),
            fn (AccessoEsterno $a): bool => $a->sigla() === $prova['servizio'] && $a->vale($utente) && $a->comeAllora($prova),
        );
    }

    /** Falso per le sessioni aperte con la password o con «Ricordami», anche se l'opzione è stata scritta a mano nel .env. */
    public function sessioneValida(Request $request, Utente $utente): bool
    {
        return ! self::attivo() || ! $request->hasSession() || $request->session()->get(self::SESSIONE) === $utente->id;
    }

    /**
     * Perché queste modifiche al .env chiuderebbero fuori chi le salva; null
     * se con i nuovi valori può ancora entrare.
     *
     * @param  array<string, string>  $modifiche
     */
    public function problema(Request $request, Utente $utente, array $modifiche): ?string
    {
        $nuovi = [];
        foreach (array_intersect_key($modifiche, self::VARIABILI) as $variabile => $valore) {
            $nuovi[self::VARIABILI[$variabile]] = $variabile === 'AUTH_SOLO_SSO' ? filter_var($valore, FILTER_VALIDATE_BOOLEAN) : $valore;
        }
        $primaAttivo = self::attivo();
        $comErano = [];
        foreach ($this->accessi->tutti() as $servizio) {
            $comErano[$servizio->sigla()] = $servizio->configurazione();
        }
        $prima = array_map(config(...), array_combine(array_keys($nuovi), array_keys($nuovi)));
        try {
            config($nuovi);

            return match (true) {
                $nuovi === [] || ! self::attivo() => null,
                $this->accessi->attivi() === [] => 'Con «Solo SSO» serve almeno un servizio di accesso attivo, tra Google e OpenID Connect.',
                ! $this->puoEntrare($utente) => 'Con «Solo SSO» resteresti fuori: il tuo utente non è collegato a un servizio che resta attivo. Collegalo prima dal tuo profilo.',
                // Credenziali nuove non si possono provare: se fossero sbagliate non rientrerebbe più nessuno
                $primaAttivo && ! array_any($this->accessi->attivi(), fn (AccessoEsterno $a): bool => $a->vale($utente) && $a->comeAllora($comErano[$a->sigla()])) => 'Con «Solo SSO» acceso un errore in questi dati chiuderebbe fuori tutti. Spegni «Solo SSO», salva i dati nuovi, prova a entrare con il servizio e poi riaccendilo.',
                $primaAttivo => null,
                // Prova che il giro completo funziona davvero, prima di chiudere l'altra porta
                ($daProvare = $this->daProvare($request, $utente)) !== null => 'Prima prova '.$daProvare->nome().' con il pulsante in questa pagina: serve a sapere che funziona e che sa confermare la tua identità. Poi accendi «Solo SSO» entro dieci minuti.',
                ! $this->provato($request, $utente) => 'Prima esci e rientra con il servizio che hai collegato: così sai che funziona. Poi torna qui e accendi «Solo SSO».',
                default => null,
            };
        } finally {
            config($prima);
        }
    }

    /** Dopo l'accensione i «Ricordami» non servono più; le sessioni aperte con la password si chiudono alla richiesta successiva. */
    public function acceso(Utente $da): void
    {
        DB::table('utenti')->whereNotNull('remember_token')->update(['remember_token' => null]);
        SessioneStaff::query()->where('ricordami', true)->update(['ricordami' => false]);
        activity('sicurezza')->causedBy($da)->log('Acceso «Solo SSO»: la password non apre più il pannello');
    }

    public function spento(Utente $da): void
    {
        activity('sicurezza')->causedBy($da)->log('Spento «Solo SSO»: la password apre di nuovo il pannello');
    }

    /** Se ha un collegamento con un servizio attivo adesso. */
    public function puoEntrare(Utente $utente): bool
    {
        return array_any($this->accessi->attivi(), fn (AccessoEsterno $a): bool => $a->vale($utente));
    }

    /** Quante persone attive non hanno ancora un collegamento. */
    public function senzaCollegamento(): int
    {
        return Utente::query()->conAccesso()->get(['id', 'google_sub', 'oidc_issuer', 'oidc_sub'])
            ->reject(fn (Utente $u): bool => $this->puoEntrare($u))->count();
    }
}
