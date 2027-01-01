<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\SessioneInUso;
use App\Http\Middleware\SpegniRicordami;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\SessioneScaduta;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** La scadenza per inattività vale per tutti, e chi la incontra capisce cosa è successo (#475). */
class SessioneInattivaTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Chiave-lunga-77!';

    private const AVVISO = 'id="sessione-in-scadenza"';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
    }

    /** In prova Laravel spegne il controllo dei moduli: qui serve acceso. */
    private function controlloModuli(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (Application $app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }

    private function utente(): Utente
    {
        return Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'password_hash' => Hash::make(self::PASSWORD)]);
    }

    private function account(): Account
    {
        return Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'password' => Hash::make(self::PASSWORD), 'attivo' => true]);
    }

    private function socio(): Socio
    {
        return Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
    }

    private function guardia(string $nome): SessionGuard
    {
        $guardia = Auth::guard($nome);
        $this->assertInstanceOf(SessionGuard::class, $guardia);

        return $guardia;
    }

    private function chiudiBrowser(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Auth::shouldUse('web');
    }

    /** @return array<string, array{0: string}> */
    public static function guardie(): array
    {
        return ['pannello' => ['web'], 'account del sito' => ['account']];
    }

    private function entraConRicordami(string $guardia): TestResponse
    {
        return $guardia === 'web'
            ? $this->post(route('login'), ['email' => $this->utente()->email, 'password' => self::PASSWORD, 'remember' => 'on'])
            : $this->post(route('pubblico.login.attempt', $this->associazione->slug), ['email' => $this->account()->email, 'password' => self::PASSWORD, 'remember' => '1']);
    }

    private function paginaProtetta(string $guardia): string
    {
        return $guardia === 'web' ? route('profile.show') : route('pubblico.account.profilo', $this->associazione->slug);
    }

    private function paginaLogin(string $guardia): string
    {
        return $guardia === 'web' ? route('login') : route('pubblico.login', $this->associazione->slug);
    }

    #[DataProvider('guardie')]
    public function test_ricordami_dura_i_giorni_impostati_e_con_zero_non_vale_piu(string $guardia): void
    {
        config(["auth.guards.{$guardia}.remember" => 14 * 1440]);
        $this->app['auth']->forgetGuards();
        $this->get($this->paginaLogin($guardia))->assertOk()->assertSee('name="remember"', false);
        $nome = $this->guardia($guardia)->getRecallerName();
        $entrata = $this->entraConRicordami($guardia)->assertRedirect()->assertCookie($nome);
        $cookie = $entrata->getCookie($nome);
        $this->assertEqualsWithDelta(now()->addDays(14)->getTimestamp(), $cookie->getExpiresTime(), 60);

        // A sessione finita il cookie fa rientrare da solo
        $this->chiudiBrowser();
        $this->withCookie($nome, (string) $cookie->getValue())->get($this->paginaProtetta($guardia))->assertOk()->assertDontSee(self::AVVISO, false);

        // Con zero no, e il browser lo butta via
        config(['auth.guards.web.remember' => 0, 'auth.guards.account.remember' => 0]);
        $this->assertTrue(SpegniRicordami::spento());
        $this->chiudiBrowser();
        $risposta = $this->withCookie($nome, (string) $cookie->getValue())->get($this->paginaProtetta($guardia))->assertRedirect($this->paginaLogin($guardia));
        $this->assertLessThan(now()->getTimestamp(), $risposta->getCookie($nome, false)->getExpiresTime());
        $this->chiudiBrowser();
        $this->get($this->paginaLogin($guardia))->assertOk()->assertDontSee('name="remember"', false);
    }

    #[DataProvider('guardie')]
    public function test_con_ricordami_spento_la_scelta_nel_modulo_si_ignora(string $guardia): void
    {
        config(['auth.guards.web.remember' => 0, 'auth.guards.account.remember' => 0]);
        $nome = $this->guardia($guardia)->getRecallerName();
        $this->entraConRicordami($guardia)->assertRedirect()->assertCookieMissing($nome);
        $this->assertTrue(Auth::guard($guardia)->check());
        $this->get($this->paginaProtetta($guardia))->assertOk()->assertSee(self::AVVISO, false);
    }

    public function test_le_due_guardie_hanno_la_stessa_durata(): void
    {
        $this->assertSame(config('auth.guards.web.remember'), config('auth.guards.account.remember'));
        $this->assertSame(30 * 1440, config('auth.guards.account.remember'));
    }

    public function test_l_avviso_c_e_solo_nelle_pagine_che_chiedono_l_accesso(): void
    {
        config(['session.lifetime' => 45]);
        $slug = $this->associazione->slug;
        $this->get(route('login'))->assertOk()->assertDontSee(self::AVVISO, false);
        $this->get(route('pubblico.home.show', $slug))->assertOk()->assertDontSee(self::AVVISO, false);

        $this->actingAs($this->utente())->get(route('profile.show'))->assertOk()
            ->assertSee(self::AVVISO, false)->assertSee('data-minuti="45"', false)
            ->assertSee('data-login="'.route('login').'"', false)->assertSee('data-rinnova="'.route('sessione.rinnova', 'web').'"', false);
        $this->actingAs($this->socio(), 'socio')->get(route('area-soci.profilo'))->assertOk()
            ->assertSee(self::AVVISO, false)->assertSee('data-login="'.route('area-soci.login').'"', false);
        $this->actingAs($this->account(), 'account')->get(route('pubblico.account.profilo', $slug))->assertOk()
            ->assertSee(self::AVVISO, false)->assertSee('data-login="'.route('pubblico.login', $slug).'"', false);
        // Le pagine aperte a tutti restano lì anche per chi è collegato
        $this->get(route('pubblico.home.show', $slug))->assertOk()->assertDontSee(self::AVVISO, false);
    }

    public function test_a_chi_e_collegato_il_server_dice_quando_ha_rinnovato_la_sessione(): void
    {
        $this->travelTo('2027-03-10 10:00:00');
        $fuori = $this->get(route('login'))->assertOk()->assertCookieMissing(SessioneInUso::COOKIE);
        $this->assertStringNotContainsString('no-store', (string) $fuori->headers->get('Cache-Control'));

        $entra = [
            'web' => fn (): mixed => $this->post(route('login'), ['email' => $this->utente()->email, 'password' => self::PASSWORD]),
            'account' => fn (): mixed => $this->post(route('pubblico.login.attempt', $this->associazione->slug), ['email' => $this->account()->email, 'password' => self::PASSWORD]),
        ];
        foreach ($entra as $guardia => $accesso) {
            $accesso();
            $pagina = $this->get($this->paginaProtetta($guardia))->assertOk();
            $cookie = $pagina->getCookie(SessioneInUso::COOKIE, false);
            // In chiaro e leggibile dalla pagina; finisce con il browser
            $this->assertSame([(string) now()->getTimestampMs(), false, 0], [$cookie?->getValue(), $cookie?->isHttpOnly(), $cookie?->getExpiresTime()]);
            $this->assertStringContainsString('no-store', (string) $pagina->headers->get('Cache-Control'));
            // Anche una pagina che non chiede l'accesso rinnova la sessione, e lo dice
            $this->travel(5)->minutes();
            $this->assertSame((string) now()->getTimestampMs(), $this->get(route('pubblico.login', $this->associazione->slug))->getCookie(SessioneInUso::COOKIE, false)?->getValue());
            $this->chiudiBrowser();
        }
    }

    public function test_le_risposte_che_non_sono_pagine_tengono_la_loro_cache(): void
    {
        $this->actingAs($this->utente());
        $risposta = $this->withSession([Auth::guard('web')->getName() => $this->utente()->id])->getJson(route('sessione.rinnova', 'web'))->assertOk();
        $this->assertNotNull($risposta->getCookie(SessioneInUso::COOKIE, false));
        $this->assertStringNotContainsString('no-store', (string) $risposta->headers->get('Cache-Control'));
    }

    public function test_i_moduli_senza_layout_spiegano_perche_si_e_tornati_indietro(): void
    {
        foreach (['struttura/preiscrizione/show', 'pubblico/prenotazioni/paga'] as $vista) {
            $this->assertStringContainsString("@include('partials.sessione-scaduta')", (string) file_get_contents(resource_path("views/{$vista}.blade.php")));
        }
    }

    public function test_resta_collegato_dice_se_l_accesso_c_e_ancora(): void
    {
        foreach (['web', 'socio', 'account'] as $guardia) {
            $this->getJson(route('sessione.rinnova', $guardia))->assertOk()->assertExactJson(['attiva' => false]);
        }
        $this->getJson('/sessione/altro')->assertNotFound();

        $this->post(route('login'), ['email' => $this->utente()->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->getJson(route('sessione.rinnova', 'web'))->assertOk()->assertExactJson(['attiva' => true]);
        $this->getJson(route('sessione.rinnova', 'socio'))->assertOk()->assertExactJson(['attiva' => false]);
    }

    public function test_il_super_admin_senza_doppio_fattore_puo_restare_collegato(): void
    {
        $super = Utente::factory()->superAdmin()->create(['password_hash' => Hash::make(self::PASSWORD), 'two_factor_confirmed_at' => null]);
        config(['sicurezza.super_admin_2fa_obbligatoria' => true]);
        $this->post(route('login'), ['email' => $super->email, 'password' => self::PASSWORD]);
        $this->getJson(route('sessione.rinnova', 'web'))->assertOk()->assertExactJson(['attiva' => true]);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function accessi(): array
    {
        return [
            'pannello, browser vecchio' => ['web', false], 'pannello, browser di oggi' => ['web', true],
            'area soci, browser vecchio' => ['socio', false], 'area soci, browser di oggi' => ['socio', true],
            'sito, browser vecchio' => ['account', false], 'sito, browser di oggi' => ['account', true],
        ];
    }

    #[DataProvider('accessi')]
    public function test_un_modulo_inviato_a_sessione_finita_riporta_al_login_e_poi_alla_pagina(string $guardia, bool $nuovo): void
    {
        $this->controlloModuli();
        [$pagina, $invio, $login] = match ($guardia) {
            'web' => [route('profile.show'), route('profile.riepilogo'), route('login')],
            'socio' => [route('area-soci.profilo'), route('area-soci.profilo.update'), route('area-soci.login')],
            default => [route('pubblico.account.profilo', $this->associazione->slug), route('pubblico.account.profilo.aggiorna', $this->associazione->slug), route('pubblico.login', $this->associazione->slug)],
        };
        // I browser di oggi dicono da dove parte la richiesta: il controllo dei moduli passa, l'accesso no
        $intestazioni = $nuovo ? ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'navigate'] : [];
        $metodo = $guardia === 'web' ? 'PUT' : 'PATCH';

        $this->from($pagina)->post($invio, ['_method' => $metodo, 'telefono' => '333'], $intestazioni)
            ->assertRedirect($login)->assertSessionHas(SessioneScaduta::ACCESSO)->assertSessionHas('url.intended', $pagina);
        $this->get($login)->assertOk()->assertSee('La sessione è scaduta per inattività: accedi di nuovo.');
        // Una volta sola
        $this->get($login)->assertOk()->assertDontSee('La sessione è scaduta');
    }

    public function test_aprire_una_pagina_senza_accesso_non_parla_di_sessione_scaduta(): void
    {
        $this->get(route('profile.show'))->assertRedirect(route('login'))->assertSessionMissing(SessioneScaduta::ACCESSO);
        $this->get(route('login', ['scaduta' => 1]))->assertOk()->assertSee('La sessione è scaduta per inattività: accedi di nuovo.');
    }

    public function test_dal_modulo_pubblico_si_torna_al_modulo_con_i_dati_ma_senza_password(): void
    {
        $this->controlloModuli();
        $modulo = route('pubblico.registrazione', $this->associazione->slug);
        $this->from($modulo)->post(route('pubblico.login.attempt', $this->associazione->slug), ['_token' => 'vecchio', 'email' => 'ada@example.com', 'password' => 'segretissima', 'segreto' => 'x'])
            ->assertRedirect($modulo)->assertSessionHas(SessioneScaduta::PAGINA)->assertSessionHasInput('email', 'ada@example.com');
        $this->assertSame(['email' => 'ada@example.com'], session()->getOldInput());
        $this->get($modulo)->assertOk()->assertSee('La pagina era aperta da troppo tempo e non è stato salvato niente.');
    }

    public function test_i_segreti_scritti_nel_modulo_non_restano_nella_sessione(): void
    {
        $this->controlloModuli();
        $segreti = ['password', 'nuova_password', 'password_confirmation', 'smtp_pass', 'stripe_secret_key', 'stripe_webhook_secret', 'paypal_client_secret', 'apple_password',
            'credenziali_json', 'google_chiave', 'bot_token', 'segreto', 'passkey', 'firma_png', 'DB_PASSWORD', 'UPDATE_GITHUB_TOKEN', '_token'];
        $tenuti = ['nome' => 'Ada', 'passaggi' => '2', 'segreta' => '1', 'codice_fiscale' => 'X', 'righe' => [['descrizione' => 'Quota']]];
        $dati = array_fill_keys($segreti, 'valore-riservato') + $tenuti;
        $dati['righe'][0]['api_key'] = 'valore-riservato';

        $this->actingAs($this->utente())->from(route('profile.show'))->post(route('profile.riepilogo'), ['_method' => 'PUT'] + $dati)->assertRedirect(route('profile.show'));
        $this->assertSame($tenuti, session()->getOldInput());
        $this->assertStringNotContainsString('valore-riservato', (string) json_encode(session()->all()));
    }

    public function test_chi_e_ancora_collegato_torna_alla_pagina_e_non_al_login(): void
    {
        $this->controlloModuli();
        $this->actingAs($this->utente())->from(route('profile.show'))->post(route('profile.riepilogo'), ['_method' => 'PUT', '_token' => 'vecchio'])
            ->assertRedirect(route('profile.show'))->assertSessionHas(SessioneScaduta::PAGINA);
    }

    public function test_script_altri_siti_e_richieste_senza_pagina_ricevono_ancora_419(): void
    {
        $this->controlloModuli();
        $login = route('login');
        $this->from($login)->postJson($login)->assertStatus(419);
        $this->from($login)->post($login, [], ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(419);
        $this->from($login)->post($login, [], ['Sec-Fetch-Mode' => 'cors'])->assertStatus(419);
        $this->from($login)->post($login, [], ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate'])->assertStatus(419);
        // Il riferimento a un altro sito non diventa un reindirizzamento
        $this->post($login, [], ['Referer' => 'https://altrove.example/trappola'])->assertStatus(419);
        $this->post(route('profile.riepilogo'), ['_method' => 'PUT'], ['Referer' => 'https://altrove.example/trappola'])
            ->assertRedirect($login)->assertSessionMissing('url.intended');
    }

    public function test_i_messaggi_del_sito_sono_tradotti(): void
    {
        foreach (['en' => 'Your session expired', 'de' => 'Deine Sitzung ist', 'fr' => 'Votre session a expiré', 'es' => 'La sesión ha caducado'] as $lingua => $testo) {
            $this->app->setLocale($lingua);
            $this->assertStringStartsWith($testo, __('La sessione è scaduta per inattività: accedi di nuovo.'));
            foreach (['Sei ancora qui?', 'Resta collegato', 'Si chiude alle', 'Per sicurezza la sessione si chiude dopo un po\' di inattività. Quello che hai scritto e non salvato andrebbe perso.', 'Il sito non risponde: copia quello che hai scritto prima che la pagina si chiuda, poi riprova.', 'La pagina era aperta da troppo tempo e non è stato salvato niente. Ricontrolla i dati e gli allegati, poi invia di nuovo.'] as $frase) {
                $this->assertNotSame($frase, __($frase), $lingua);
            }
        }
    }
}
