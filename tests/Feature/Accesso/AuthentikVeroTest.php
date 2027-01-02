<?php

namespace Tests\Feature\Accesso;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\AccessoSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * L'accesso con un Authentik vero, al posto di ProviderOidcFinto: pagine,
 * chiavi, token e avvisi di uscita sono i suoi. Nel giro normale non c'è:
 *
 *   bash .github/authentik/avvia.sh CARTELLA && source CARTELLA/prove.env
 *   php artisan test --group=authentik
 */
#[Group('authentik')]
class AuthentikVeroTest extends TestCase
{
    use RefreshDatabase;

    private const AUTHENTIK = 'https://localhost:9443';

    private const ISSUER = self::AUTHENTIK.'/application/o/gestionale/';

    private const RICEVITORE = 'http://localhost:8089/';

    private Associazione $associazione;

    private Utente $utente;

    /** Il browser della persona, con la sua sessione su Authentik. */
    private CookieJar $browser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertNotFalse(getenv('GA_PROVE_SEGRETO'), 'Manca Authentik: vedi .github/authentik/avvia.sh');
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
        Notification::fake();
        url()->useOrigin('http://localhost');
        config(['services.oidc' => [
            'issuer' => self::ISSUER, 'client_id' => 'gestionale-prove', 'client_secret' => Crypt::encryptString((string) getenv('GA_PROVE_SEGRETO')),
            'nome' => 'Authentik', 'host_privati' => 'localhost:9443', 'gruppi' => null, 'dichiarazione_gruppi' => null, 'scope' => 'profile',
        ]]);
        Http::globalOptions(['verify' => getenv('GA_PROVE_CERTIFICATO')]);

        $this->associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->browser = new CookieJar;
        $this->avvisi();
    }

    /** @param  array<string, mixed>  $opzioni */
    private function richiesta(string $metodo, string $indirizzo, array $opzioni = []): \Psr\Http\Message\ResponseInterface
    {
        return (new Client)->request($metodo, $indirizzo, $opzioni + [
            'cookies' => $this->browser, 'verify' => getenv('GA_PROVE_CERTIFICATO'), 'allow_redirects' => false, 'http_errors' => false, 'timeout' => 60,
            'headers' => ['X-authentik-CSRF' => (string) $this->browser->getCookieByName('authentik_csrf')?->getValue(), 'Referer' => self::AUTHENTIK.'/'],
        ]);
    }

    /**
     * Percorre le pagine di Authentik come farebbe il browser, fino al ritorno.
     *
     * @return array{string, bool} indirizzo di ritorno e se Authentik ha chiesto la password
     */
    private function percorri(string $indirizzo, string $chi): array
    {
        $chiesta = false;
        for ($passo = 0; $passo < 15; $passo++) {
            if (str_starts_with($indirizzo, route('oidc.ritorno'))) {
                return [$indirizzo, $chiesta];
            }
            $this->assertStringStartsWith(self::AUTHENTIK.'/', $indirizzo);
            if (preg_match('#^/if/flow/([\w-]+)/#', (string) parse_url($indirizzo, PHP_URL_PATH), $flusso) === 1) {
                [$verso, $conPassword] = $this->flusso($flusso[1], (string) parse_url($indirizzo, PHP_URL_QUERY), $chi);
                $chiesta = $chiesta || $conPassword;
            } else {
                $risposta = $this->richiesta('GET', $indirizzo);
                $this->assertSame(302, $risposta->getStatusCode(), $indirizzo."\n".substr((string) $risposta->getBody(), 0, 2000));
                $verso = $risposta->getHeaderLine('Location');
            }
            $indirizzo = (string) UriResolver::resolve(Utils::uriFor($indirizzo), Utils::uriFor($verso));
        }
        $this->fail('Authentik gira in tondo: '.$indirizzo);
    }

    /** @return array{string, bool} dove manda il flusso e se ha chiesto la password */
    private function flusso(string $slug, string $query, string $chi): array
    {
        $api = self::AUTHENTIK."/api/v3/flows/executor/$slug/?".http_build_query(['query' => $query]);
        $chiesta = false;
        $risposta = $this->richiesta('GET', $api);
        for ($passo = 0; $passo < 10; $passo++) {
            if ($risposta->getStatusCode() === 302) {
                $risposta = $this->richiesta('GET', (string) UriResolver::resolve(Utils::uriFor($api), Utils::uriFor($risposta->getHeaderLine('Location'))));

                continue;
            }
            $sfida = json_decode((string) $risposta->getBody(), true);
            $tipo = is_array($sfida) ? ($sfida['component'] ?? null) : null;
            if ($tipo === 'xak-flow-redirect') {
                return [$sfida['to'], $chiesta];
            }
            $dati = match ($tipo) {
                'ak-stage-identification' => ['uid_field' => $chi],
                'ak-stage-password' => ['password' => (string) getenv('GA_PROVE_PASSWORD')],
                default => $this->fail("Passo di Authentik inatteso in $slug: ".substr((string) $risposta->getBody(), 0, 2000)),
            };
            $chiesta = $chiesta || $tipo === 'ak-stage-password';
            $risposta = $this->richiesta('POST', $api, ['json' => ['component' => $tipo] + $dati]);
        }
        $this->fail("Il flusso $slug non finisce: ".substr((string) $risposta->getBody(), 0, 2000));
    }

    /**
     * Dalla nostra pagina ad Authentik e ritorno.
     *
     * @param  TestResponse<Response>  $partenza
     * @return array{TestResponse<Response>, bool} la nostra risposta e se Authentik ha chiesto la password
     */
    private function giro(TestResponse $partenza, string $chi = 'ada'): array
    {
        [$ritorno, $chiesta] = $this->percorri($this->verso($partenza), $chi);

        // Il ritorno è una pagina che prosegue dal nostro sito, dove il cookie di sessione c'è
        return [$this->get($this->verso($this->get($ritorno))), $chiesta];
    }

    /** @param  TestResponse<Response>  $risposta */
    private function verso(TestResponse $risposta): string
    {
        return preg_match('/<a href="([^"]+)" id="prosegui"/', (string) $risposta->getContent(), $trovato) === 1
            ? html_entity_decode($trovato[1])
            : (string) $risposta->assertRedirect()->headers->get('Location');
    }

    private function collegaUtente(): void
    {
        $this->actingAs($this->utente)->withSession(['auth.password_confirmed_at' => time()]);
        [$risposta] = $this->giro($this->get('/profilo/oidc/collega'));
        $risposta->assertRedirect(route('profile.show'))->assertSessionHas('success');
    }

    private function esci(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
    }

    /** La persona esce da Authentik. */
    private function esceDaAuthentik(): void
    {
        $this->flusso('default-invalidation-flow', '', '');
    }

    /** @return list<string> i «logout_token» arrivati, una volta sola */
    private function avvisi(int $attesi = 0): array
    {
        $avvisi = [];
        for ($secondi = 0; $secondi < 90; $secondi += 1) {
            try {
                foreach (json_decode((string) $this->richiesta('GET', self::RICEVITORE)->getBody(), true) as $corpo) {
                    parse_str($corpo, $dati);
                    $avvisi[] = (string) ($dati['logout_token'] ?? '');
                }
            } catch (TransferException $e) {
                $this->fail('Il ricevitore degli avvisi non risponde: '.$e->getMessage());
            }
            if (count($avvisi) >= $attesi) {
                return $avvisi;
            }
            sleep(1);
        }
        $this->fail('Authentik non ha mandato l\'avviso di uscita.');
    }

    public function test_dal_profilo_si_collega_e_poi_si_entra_senza_ridare_la_password(): void
    {
        $this->collegaUtente();
        $utente = $this->utente->fresh();
        $this->assertSame([self::ISSUER, 'ada@example.org'], [$utente->oidc_issuer, $utente->oidc_email]);
        $this->assertNotEmpty($utente->oidc_sub);

        $this->esci();
        [$risposta, $chiesta] = $this->giro($this->get('/accesso/oidc'));
        $risposta->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->utente, 'web');
        $this->assertFalse($chiesta, 'Con la sessione aperta su Authentik si entra e basta.');
    }

    public function test_chi_non_ha_collegato_l_account_non_entra(): void
    {
        $this->collegaUtente();
        $this->esci();
        $this->browser = new CookieJar;

        [$risposta, $chiesta] = $this->giro($this->get('/accesso/oidc'), 'bruno');
        $this->assertTrue($chiesta);
        $risposta->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
        $this->assertGuest('web');
    }

    public function test_la_conferma_dell_identita_fa_rifare_l_accesso_ogni_volta(): void
    {
        $this->collegaUtente();
        $this->utente->fresh()->forceFill(['senza_password' => true])->save();
        $this->esci();
        $this->giro($this->get('/accesso/oidc'))[0]->assertRedirect('/dashboard');

        foreach (['la prima volta', 'passati 30 secondi'] as $quando) {
            session()->forget('auth.password_confirmed_at');
            [$risposta, $chiesta] = $this->giro($this->get('/profilo/oidc/conferma'));
            $risposta->assertRedirect()->assertSessionHas('auth.password_confirmed_at');
            $this->assertTrue($chiesta, $quando);
            // Authentik conta i secondi dall'ultimo accesso con il suo orologio
            $quando === 'la prima volta' && sleep(32);
        }
    }

    public function test_la_sessione_rimasta_aperta_su_authentik_non_conferma_l_identita(): void
    {
        $this->collegaUtente();
        $this->utente->fresh()->forceFill(['senza_password' => true])->save();
        $this->esci();
        $this->giro($this->get('/accesso/oidc'))[0]->assertRedirect('/dashboard');
        session()->forget('auth.password_confirmed_at');

        // Chi trova il computer acceso toglie dall'indirizzo la richiesta di rifare l'accesso
        $this->travel(2)->minutes();
        $verso = $this->verso($this->get('/profilo/oidc/conferma'));
        $this->assertStringContainsString('&prompt=login&max_age=30', $verso);
        [$ritorno, $chiesta] = $this->percorri(str_replace('&prompt=login&max_age=30', '', $verso), 'ada');
        $this->assertFalse($chiesta);

        $this->get($this->verso($this->get($ritorno)))->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
    }

    public function test_il_filtro_sui_gruppi_legge_quelli_di_authentik(): void
    {
        $this->collegaUtente();
        $bruno = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->esci();
        $suo = $this->browser;
        $this->browser = new CookieJar;
        $this->actingAs($bruno)->withSession(['auth.password_confirmed_at' => time()]);
        $this->giro($this->get('/profilo/oidc/collega'), 'bruno')[0]->assertSessionHas('success');
        config(['services.oidc.gruppi' => 'direttivo']);

        $this->esci();
        $this->giro($this->get('/accesso/oidc'), 'bruno')[0]->assertSessionHasErrors(['oidc' => 'Il tuo account Authentik non è in un gruppo che può entrare nel gestionale.']);
        $this->assertGuest('web');

        $this->esci();
        $this->browser = $suo;
        $this->giro($this->get('/accesso/oidc'))[0]->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->utente, 'web');

        // Senza «profile» Authentik non dice i gruppi: la guida chiede di aggiungerlo
        config(['services.oidc.scope' => null]);
        $this->esci();
        $this->giro($this->get('/accesso/oidc'))[0]->assertSessionHasErrors('oidc');
        $this->assertStringContainsString('non dice di quali gruppi fai parte', session('errors')->first('oidc'));
    }

    public function test_con_il_segreto_sbagliato_non_entra_nessuno(): void
    {
        $this->collegaUtente();
        $this->esci();
        config(['services.oidc.client_secret' => Crypt::encryptString('sbagliato')]);

        $this->giro($this->get('/accesso/oidc'))[0]->assertRedirect(route('login'))->assertSessionHasErrors('oidc');
        $this->assertGuest('web');
    }

    public function test_chi_esce_da_authentik_esce_dal_pannello(): void
    {
        $this->collegaUtente();
        $this->esci();
        $this->giro($this->get('/accesso/oidc'))[0]->assertRedirect('/dashboard');
        $this->get('/profilo')->assertOk();

        // Un'altra persona che esce non lo tocca
        $suo = $this->browser;
        $this->browser = new CookieJar;
        $this->percorri($this->indirizzoDiUnAltroBrowser(), 'bruno');
        $this->esceDaAuthentik();
        $this->consegna();
        $this->get('/profilo')->assertOk();

        $this->browser = $suo;
        $this->esceDaAuthentik();
        $this->consegna();
        $this->get('/profilo')->assertRedirect('/login');
        $this->assertGuest('web');
    }

    public function test_il_socio_collega_l_account_entra_ed_esce_con_authentik(): void
    {
        AccessoSettings::per($this->associazione)->aggiorna(['oidc' => true]);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $socio->forceFill(['password_hash' => Hash::make('segreta-123')])->save();
        // Il filtro dello staff non riguarda i soci
        config(['services.oidc.gruppi' => 'direttivo']);

        $this->actingAs($socio->fresh(), 'socio');
        $this->giro($this->post(route('area-soci.oidc.collega'), ['password' => 'segreta-123'])->assertOk(), 'bruno')[0]
            ->assertRedirect(route('area-soci.profilo').'#oidc')->assertSessionHas('success');
        $this->assertSame([self::ISSUER, 'bruno@example.org'], array_values($socio->fresh()->only(['oidc_issuer', 'oidc_email'])));

        $this->esci();
        [$risposta, $chiesta] = $this->giro($this->get(route('area-soci.oidc.entra')), 'bruno');
        $risposta->assertRedirect(route('area-soci.dashboard'));
        $this->assertFalse($chiesta);
        $this->assertAuthenticatedAs($socio, 'socio');
        $this->assertGuest('web');
        $this->get(route('area-soci.profilo'))->assertOk();

        $this->esceDaAuthentik();
        $this->consegna();
        $this->get(route('area-soci.profilo'))->assertRedirect(route('area-soci.login'));
        $this->assertGuest('socio');
    }

    /** Porta al gestionale l'avviso mandato da Authentik, e fa ripartire la richiesta dopo da una sessione riletta. */
    private function consegna(): void
    {
        foreach ($this->avvisi(1) as $token) {
            $this->post('/accesso/oidc/uscita', ['logout_token' => $token])->assertOk();
        }
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
    }

    /** Una richiesta di accesso che non passa dalla nostra sessione: qui conta solo entrare su Authentik. */
    private function indirizzoDiUnAltroBrowser(): string
    {
        return self::AUTHENTIK.'/application/o/authorize/?'.http_build_query([
            'response_type' => 'code', 'client_id' => 'gestionale-prove', 'redirect_uri' => route('oidc.ritorno'), 'scope' => 'openid', 'state' => 'altro', 'nonce' => 'altro',
        ]);
    }
}
