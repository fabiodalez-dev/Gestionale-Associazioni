<?php

namespace App\Support\E2e;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Progetto;
use App\Models\Socio;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;

/**
 * Elenco delle pagine GET da controllare a 390 px (spec E2E 21-mobile-390).
 *
 * Ogni rotta GET registrata finisce in UNO dei tre gruppi:
 * - 'aree': pagina da aprire, con i parametri riempiti dai dati del tenant e2e,
 *   raggruppata per chi la vede (admin, soci, account, pubblico);
 * - 'escluse': non è una pagina da impaginare (API, installer, export, PDF,
 *   download, kiosk, risposte JSON);
 * - 'saltate': sarebbe una pagina, ma l'URL non si può costruire qui (URL
 *   firmato, token monouso, nessun record del tenant), con il motivo.
 *
 * tests/Feature/E2e/RotteMobileTest confronta le esclusioni con il tipo di
 * ritorno delle azioni: una pagina (View) esclusa per errore da una delle
 * regex, o una risposta JSON finita tra le pagine, fanno fallire il test.
 */
final class RotteMobile
{
    public const AREE = ['admin', 'soci', 'account', 'pubblico'];

    /**
     * Escluse per prefisso o percorso: non sono pagine dell'interfaccia.
     *
     * @var array<string, string> regex sull'URI => motivo
     */
    private const ESCLUSE = [
        '#^(api|sanctum|docs/api)(/|\.|$)#' => 'API',
        '#^install(/|$)#' => 'installer',
        '#^_debugbar(/|$)#' => 'strumento di sviluppo',
        '#^webhooks/#' => 'notifica di un servizio esterno',
        '#^(up|health(/json)?|storage/\{path\})$#' => 'endpoint tecnico',
        '#kiosk#' => 'kiosk a schermo intero',
        '#(^|/)(export|esporta-csv|excel|pdf|report-pdf|download|ricevuta|file|foto|stampa|tessere-stampa-massiva|dati-personali|attestato-volontariato|nota-spese|foglio-presenze\.pdf|biglietto\.pdf)(/|$)#' => 'export, PDF o download',
        // «economia/fascicolo» invece è una pagina
        '#^(bandi/\{bando\}|pratiche-registri/\{pratica\})/fascicolo$#' => 'export, PDF o download',
        '#\.(ics|pdf|json|geojson|csv)$#' => 'export, PDF o download',
        '#\.xml$#' => 'sitemap o feed XML, non una pagina',
        '#(^|/)(search|soci-search|utenti-search|ricerca-globale|verifica-dati|conteggio-destinatari|contatore|controlla|stato|confirmed-password-status|cerca|comuni)$#' => 'risposta JSON',
        '#^email/log/\{log\}$#' => 'risposta JSON (dettaglio aperto nel modale)',
        '#^user/two-factor-#' => 'risposta JSON',
        '#^invito/\{utente\}/(google|oidc)$#' => 'passaggio verso Google o l\'SSO dal link di invito',
        '#^area-soci/oidc$#' => 'passaggio verso l\'SSO, prosegue da solo',
        '#^(accesso|profilo)/(google|oidc)(/|$)#' => 'passaggio verso Google o l\'SSO e ritorno, prosegue da solo',
        '#^email/anteprime/\{codice\}$#' => "anteprima di un'email (layout email, non pagina dell'app)",
    ];

    /**
     * Parametri senza binding a un modello che si possono comunque riempire.
     *
     * @var array<string, string> nome parametro => valore
     */
    private const PARAMETRI_FISSI = [
        'tipo' => 'progetti',
        'esito' => 'inviata',
    ];

    /**
     * Pagine che vogliono un record particolare: colonna che non deve
     * essere vuota sul record usato per il parametro.
     *
     * @var array<string, array<string, string>> uri => [parametro => colonna]
     */
    private const RECORD_CON = [
        'annunci/{annuncio}/telegram' => ['annuncio' => 'pubblicato_dal'],
        'raccolte-fondi/{raccolta}/telegram' => ['raccolta' => 'testo'],
        'mansioni/{mansione}/telegram' => ['mansione' => 'impegno'],
        'eventi/{evento}/serie' => ['evento' => 'serie_id'],
        'area-soci/spazi/{spazio}' => ['spazio' => 'soci_dalle'],
        'area-soci/lezioni/{lezione}' => ['lezione' => 'istruttore_id'],
        // Solo un import ancora in corso ha la pagina di avanzamento (gli
        // altri rimandano al dettaglio): ha ancora il file parcheggiato
        'soci/import/{importazione}/avanzamento' => ['importazione' => 'percorso_file'],
        // Senza doppio fattore attivo rimanda all'elenco
        'utenti/{utente}/doppio-fattore' => ['utente' => 'two_factor_confirmed_at'],
    ];

    private function router(): Router
    {
        return app(Router::class);
    }

    /**
     * Con $risolvi = false l'elenco non dipende dai dati: le rotte con
     * parametri di modello restano nelle aree con url null (la spec le usa
     * per i titoli dei test, stabili tra processo principale e worker).
     * Con $risolvi = true gli URL sono riempiti dai record del tenant; se
     * manca un record url resta null e 'motivo' dice quale.
     *
     * @return array{aree: array<string, list<array{nome: string, uri: string, url: string|null, motivo: string|null}>>, saltate: list<array{uri: string, motivo: string}>, escluse: list<array{uri: string, motivo: string}>}
     */
    public function elenco(?Associazione $tenant, bool $risolvi = true): array
    {
        $aree = array_fill_keys(self::AREE, []);
        $saltate = [];
        $escluse = [];

        foreach ($this->rotteGet() as $route) {
            $uri = $route->uri();

            $motivo = $this->motivoEsclusione($uri);
            if ($motivo !== null) {
                $escluse[] = ['uri' => $uri, 'motivo' => $motivo];

                continue;
            }

            if ($this->haMiddleware($route, 'ValidateSignature')) {
                $saltate[] = ['uri' => $uri, 'motivo' => 'URL firmato'];

                continue;
            }

            $tipi = $this->tipiParametri($route);
            $nonDerivabile = $this->parametroNonDerivabile($route, $tipi);
            if ($nonDerivabile !== null) {
                $saltate[] = ['uri' => $uri, 'motivo' => "parametro {{$nonDerivabile}} senza modello (token o valore non derivabile)"];

                continue;
            }

            $url = null;
            $motivo = null;
            if ($risolvi) {
                $url = $this->url($route, $tipi, $tenant, $motivo);
            } elseif ($route->parameterNames() === []) {
                $url = '/'.trim($uri, '/');
            }

            $aree[$this->area($route)][] = [
                'nome' => $route->getName() ?? $uri,
                'uri' => $uri,
                'url' => $url,
                'motivo' => $motivo,
            ];
        }

        return ['aree' => $aree, 'saltate' => $saltate, 'escluse' => $escluse];
    }

    /**
     * Rotte GET uniche per URI (la HEAD implicita non conta).
     *
     * @return list<Route>
     */
    public function rotteGet(): array
    {
        $rotte = [];
        foreach ($this->router()->getRoutes()->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true)) {
                $rotte[$route->uri()] ??= $route;
            }
        }
        ksort($rotte);

        return array_values($rotte);
    }

    private function motivoEsclusione(string $uri): ?string
    {
        foreach (self::ESCLUSE as $regex => $motivo) {
            if (preg_match($regex, $uri) === 1) {
                return $motivo;
            }
        }

        return null;
    }

    private function area(Route $route): string
    {
        return match (true) {
            $this->haMiddleware($route, 'AutenticaSocio') => 'soci',
            $this->haMiddleware($route, 'AutenticaAccount') => 'account',
            $this->haMiddleware($route, 'Authenticate') => 'admin',
            default => 'pubblico',
        };
    }

    private function haMiddleware(Route $route, string $nome): bool
    {
        // Nomi risolti (alias 'auth', 'signed'... → classi), parametri inclusi
        foreach ($this->router()->gatherRouteMiddleware($route) as $middleware) {
            if (is_string($middleware) && preg_match('/(^|\\\\)'.preg_quote($nome, '/').'($|:)/', $middleware) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string> nome parametro => classe
     */
    private function tipiParametri(Route $route): array
    {
        $tipi = [];
        foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $parametro) {
            $tipo = $parametro->getType();
            if ($tipo instanceof \ReflectionNamedType) {
                $tipi[$parametro->getName()] = $tipo->getName();
            }
        }

        return $tipi;
    }

    /**
     * Primo parametro obbligatorio che non si può ricavare dai dati del
     * tenant (token, nomi di file, id di sessione), o null.
     *
     * @param  array<string, string>  $tipi
     */
    private function parametroNonDerivabile(Route $route, array $tipi): ?string
    {
        $opzionali = $this->parametriOpzionali($route->uri());
        $nomi = $route->parameterNames();

        foreach ($nomi as $nome) {
            $derivabile = $nome === 'associazione'
                || isset(self::PARAMETRI_FISSI[$nome])
                || isset($tipi[$nome])
                || in_array($nome, $opzionali, true)
                || ($nome === 'id' && in_array('tipo', $nomi, true));

            if (! $derivabile) {
                return $nome;
            }
        }

        return null;
    }

    /**
     * URL relativo con i parametri riempiti; null (e $motivo) se manca un record.
     *
     * @param  array<string, string>  $tipi
     */
    private function url(Route $route, array $tipi, ?Associazione $tenant, ?string &$motivo): ?string
    {
        $uri = $route->uri();
        $opzionali = $this->parametriOpzionali($uri);
        $valori = [];

        foreach ($route->parameterNames() as $nome) {
            $valore = $this->valore($nome, $tipi[$nome] ?? null, $route, $tenant, $valori);

            if ($valore === null && ! in_array($nome, $opzionali, true)) {
                $motivo = 'nessun record '.class_basename($tipi[$nome] ?? $nome).' nel tenant e2e';

                return null;
            }
            $valori[$nome] = $valore;
        }

        $url = preg_replace_callback('/\{(\w+)(:\w+)?\??\}/', fn (array $m): string => rawurlencode((string) ($valori[$m[1]] ?? '')), $uri);

        return '/'.trim((string) preg_replace('#/+#', '/', (string) $url), '/');
    }

    /** @return list<string> */
    private function parametriOpzionali(string $uri): array
    {
        preg_match_all('/\{(\w+)\?\}/', $uri, $m);

        return $m[1];
    }

    /**
     * @param  class-string|null  $classe
     * @param  array<string, string|null>  $giaRisolti
     */
    private function valore(string $nome, ?string $classe, Route $route, ?Associazione $tenant, array $giaRisolti): ?string
    {
        if ($tenant === null) {
            return null;
        }

        // a/{associazione:slug} ha il binding sullo slug; preiscrizione e
        // privacy-policy prendono l'id (UUID) come stringa
        if ($nome === 'associazione') {
            return $classe !== null ? $tenant->slug : $tenant->id;
        }

        if (isset(self::PARAMETRI_FISSI[$nome])) {
            return self::PARAMETRI_FISSI[$nome];
        }

        // allegati/{tipo}/{id}: id del progetto del tenant
        if ($nome === 'id' && ($giaRisolti['tipo'] ?? null) === 'progetti') {
            $classe = Progetto::class;
        }

        if ($classe === null || ! is_subclass_of($classe, Model::class)) {
            return null;
        }

        $record = $this->record($classe, $tenant, self::RECORD_CON[$route->uri()][$nome] ?? null);
        if ($record === null) {
            return null;
        }

        $campo = $route->bindingFieldFor($nome);

        return (string) ($campo !== null ? $record->getAttribute($campo) : $record->getRouteKey());
    }

    /**
     * Primo record del tenant (il socio e l'account delle fixture mobile
     * quando il modello è il loro).
     *
     * @param  class-string<Model>  $classe
     */
    private function record(string $classe, Associazione $tenant, ?string $nonVuota = null): ?Model
    {
        $query = $classe::query()->withoutGlobalScopes();
        $modello = new $classe;

        if ($classe === Socio::class) {
            $query->where('email', RotteMobileDati::SOCIO_EMAIL);
        } elseif ($classe === Account::class) {
            $query->where('email', RotteMobileDati::ACCOUNT_EMAIL);
        } elseif (Schema::hasColumn($modello->getTable(), 'associazione_id')) {
            $query->where('associazione_id', $tenant->id);
        }

        if ($nonVuota !== null) {
            $query->whereNotNull($nonVuota);
        }

        return $query->orderBy($modello->getKeyName())->first();
    }
}
