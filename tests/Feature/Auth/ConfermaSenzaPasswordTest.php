<?php

namespace Tests\Feature\Auth;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\ClienteGoogle;
use App\Services\Accesso\SenzaPassword;
use App\Services\Esportazione\EsportaAssociazione;
use App\Services\Sistema\CronDiRiserva;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Mockery\MockInterface;
use Tests\TestCase;

/** Conferma dell'identità di chi entra solo con Google o con l'SSO (#306). */
class ConfermaSenzaPasswordTest extends TestCase
{
    use ProviderOidcFinto, RefreshDatabase;

    private Associazione $associazione;

    private Utente $utente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->accendiOidc();
        $this->associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->utente->syncRoles(['admin_associazione']);
        app(AccessoOidc::class)->collega($this->utente, self::SUB, '');
        $this->utente->forceFill(['senza_password' => true])->save();
        $this->actingAs($this->utente)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function conDoppioFattore(): void
    {
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturnUsing(fn (string $segreto, string $codice): bool => $codice === '123456'));
        $this->utente->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();
    }

    private function conGoogle(): void
    {
        config(['services.oidc.client_id' => null, 'services.google' => ['client_id' => 'prova.apps', 'client_secret' => Crypt::encryptString('segreto'), 'domini' => 'faro.it']]);
        DB::table('utenti')->where('id', $this->utente->id)->update(['google_sub' => '123', 'oidc_sub' => null, 'oidc_issuer' => null]);
        $this->actingAs($this->utente = $this->utente->fresh());
    }

    public function test_attiva_la_verifica_in_due_passaggi_rifacendo_l_accesso(): void
    {
        $this->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
        $this->get(route('password.confirm'))->assertOk()->assertSee('Conferma con Faro ID')->assertDontSee('name="password"', false)->assertDontSee('name="codice"', false);

        $this->dichiarazioni = ['auth_time' => time()];
        $ritorno = $this->ritornoOidc($this->get('/profilo/oidc/conferma'));
        $this->assertSame(['login', '30'], [$this->richiestaOidc['prompt'], $this->richiestaOidc['max_age']]);
        $this->get($ritorno)->assertRedirect()->assertSessionHas('auth.password_confirmed_at');

        $this->post(route('two-factor.enable'))->assertSessionHas('status', 'two-factor-authentication-enabled');
    }

    public function test_senza_un_accesso_nuovo_la_conferma_non_vale(): void
    {
        $casi = [
            'senza auth_time' => [],
            'sessione già aperta sul provider' => ['auth_time' => time() - 600],
            'auth_time scritto come testo' => ['auth_time' => (string) time()],
            'un altro account' => ['auth_time' => time(), 'sub' => 'altra-persona'],
        ];
        foreach ($casi as $caso => $dichiarazioni) {
            $this->dichiarazioni = $dichiarazioni;
            $this->get($this->ritornoOidc($this->get('/profilo/oidc/conferma')))->assertRedirect('/profilo')->assertSessionHas('error');
            $this->assertFalse(session()->has('auth.password_confirmed_at'), $caso);
        }

        // Iniziata da una persona, finita nella sessione di un'altra
        $this->dichiarazioni = ['auth_time' => time()];
        $ritorno = $this->ritornoOidc($this->get('/profilo/oidc/conferma'));
        $altra = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($altra)->get($ritorno)->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
    }

    public function test_chi_ha_una_password_conferma_solo_con_quella(): void
    {
        $this->utente->update(['password_hash' => 'Cavallo-Lampada-Nuvola-73']);
        $this->assertFalse($this->utente->fresh()->senza_password);
        $this->conDoppioFattore();

        $this->get(route('password.confirm'))->assertOk()->assertSee('name="password"', false)->assertDontSee('Conferma con Faro ID')->assertDontSee('name="codice"', false);
        $this->get('/profilo/oidc/conferma')->assertNotFound();
        $this->post(route('conferma.codice'), ['codice' => '123456'])->assertNotFound();
    }

    public function test_conferma_con_il_codice_e_tentativi_limitati(): void
    {
        $this->post(route('conferma.codice'), ['codice' => '123456'])->assertNotFound();
        $this->conDoppioFattore();
        $this->get(route('password.confirm'))->assertSee('name="codice"', false);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('conferma.codice'), ['codice' => '000000'])->assertSessionHasErrors(['codice' => 'Codice non corretto. Ogni codice vale una volta sola: se l\'hai appena usato aspetta il prossimo.']);
        }
        $this->post(route('conferma.codice'), ['codice' => '123456'])->assertSessionHasErrors('codice');
        $this->assertFalse(session()->has('auth.password_confirmed_at'));

        $this->travel(11)->minutes();
        $this->post(route('conferma.codice'), ['codice' => '123 456'])->assertRedirect()->assertSessionHas('auth.password_confirmed_at');
    }

    public function test_un_codice_di_recupero_vale_una_volta_e_non_per_le_azioni_delicate(): void
    {
        $this->conGoogle();
        $this->conDoppioFattore();
        $this->mock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(false));
        $this->utente->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['abcdefghij-1234567890', 'klmnopqrst-1234567890']))])->save();

        $this->post(route('conferma.codice'), ['codice' => 'abcdefghij-0000000000'])->assertSessionHasErrors(['codice' => 'Codice di recupero non corretto o già usato.']);
        $this->post(route('esportazione.store'), ['codice' => 'abcdefghij-1234567890'])->assertSessionHasErrors('codice');
        $this->post(route('conferma.codice'), ['codice' => 'abcdefghij-1234567890'])->assertSessionHasNoErrors()->assertSessionHas('auth.password_confirmed_at');
        $this->assertNotContains('abcdefghij-1234567890', $this->utente->fresh()->recoveryCodes());

        // Troppi tentativi: lo dice, e nemmeno il codice giusto passa
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('conferma.codice'), ['codice' => 'abcdefghij-1234567890'])->assertSessionHasErrors('codice');
        }
        $this->post(route('conferma.codice'), ['codice' => 'klmnopqrst-1234567890'])->assertSessionHasErrors(['codice' => 'Troppi tentativi: riprova tra qualche minuto.']);

        // Con il telefono perso si spegne la verifica e si ricomincia
        $this->delete(route('two-factor.disable'))->assertSessionHasNoErrors();
        $this->assertNull($this->utente->fresh()->two_factor_secret);
    }

    public function test_il_profilo_mostra_i_codici_di_recupero_solo_dopo_la_conferma(): void
    {
        $this->conGoogle();
        $this->conDoppioFattore();
        $this->utente->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['abcdefghij-1234567890']))])->save();

        $this->get('/profilo')->assertOk()->assertDontSee('abcdefghij-1234567890')->assertSee('Conferma chi sei per vederli');
        $this->post(route('conferma.codice'), ['codice' => '123456'])->assertRedirect('/profilo');
        $this->get('/profilo')->assertOk()->assertSee('abcdefghij-1234567890');
        config(['auth.password_timeout' => 60]);
        $this->travel(2)->minutes();
        $this->get('/profilo')->assertOk()->assertDontSee('abcdefghij-1234567890');

        // Per chi ha una password i codici non confermano niente: resta com'era
        $this->utente->forceFill(['senza_password' => false])->save();
        $this->get('/profilo')->assertOk()->assertSee('abcdefghij-1234567890');
    }

    public function test_dopo_un_cambio_di_provider_si_collega_l_account_nuovo(): void
    {
        $this->conDoppioFattore();
        config(['services.oidc.issuer' => 'https://nuovo.faro.it/']);
        $this->get('/profilo')->assertOk()->assertSee('provider che non si usa più')->assertSee('Collega account Faro ID');
    }

    public function test_google_conferma_solo_la_prima_attivazione_della_verifica(): void
    {
        $this->conGoogle();
        $this->get(route('password.confirm'))->assertOk()->assertSee('Conferma con Google');
        $this->get('/profilo/oidc/conferma')->assertNotFound();

        // Se c'è anche l'SSO, che prova un accesso nuovo, Google non basta più
        $this->accendiOidc();
        app(AccessoOidc::class)->collega($this->utente, self::SUB, '');
        $this->get(route('password.confirm'))->assertOk()->assertSee('Conferma con Faro ID')->assertDontSee('Conferma con Google');
        $this->get('/profilo/google/conferma')->assertNotFound();
        $this->conGoogle();

        $this->conDoppioFattore();
        $this->get(route('password.confirm'))->assertOk()->assertDontSee('Conferma con Google')->assertSee('name="codice"', false);
        $this->get('/profilo/google/conferma')->assertNotFound();
    }

    public function test_azione_delicata_con_accesso_rifatto_e_codice(): void
    {
        $this->conDoppioFattore();
        $this->mock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(false));
        $this->mock(EsportaAssociazione::class, fn (MockInterface $m) => $m->shouldReceive('avvia')->never());
        $pagina = route('esportazione.index');

        $this->get($pagina)->assertOk()->assertSee('Conferma con Faro ID')->assertDontSee('name="codice"', false);
        $this->post(route('esportazione.store'), ['codice' => '123456'])->assertSessionHasErrors(['codice' => 'Prima conferma la tua identità con Faro ID, poi scrivi il codice.']);
        // Il solo codice conferma la password del profilo, non un'azione delicata
        $this->post(route('conferma.codice'), ['codice' => '123456'])->assertSessionHas('auth.password_confirmed_at');
        $this->post(route('esportazione.store'), ['codice' => '123456'])->assertSessionHasErrors('codice');

        // Dopo il giro si torna alla pagina di partenza, che chiede solo il codice
        $this->dichiarazioni = ['auth_time' => time()];
        $this->get($this->ritornoOidc($this->from($pagina)->get('/profilo/oidc/conferma')))->assertRedirect($pagina);
        $this->get($pagina)->assertOk()->assertSee('name="codice"', false)->assertDontSee('name="password"', false);
        $this->post(route('esportazione.store'), ['codice' => '000000'])->assertSessionHasErrors('codice');

        $this->travel(11)->minutes();
        $this->get($pagina)->assertOk()->assertSee('Conferma con Faro ID');
    }

    public function test_azione_delicata_con_google_chiede_il_solo_codice(): void
    {
        $this->conGoogle();
        $this->conDoppioFattore();
        $this->mock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(false));

        $this->get(route('esportazione.index'))->assertOk()->assertSee('name="codice"', false)->assertDontSee('name="password"', false);
        $this->post(route('esportazione.store'), ['codice' => '000000'])->assertSessionHasErrors('codice');
        $this->post(route('esportazione.store'), ['codice' => '123456'])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_la_conferma_non_rimanda_a_un_altro_sito(): void
    {
        $this->dichiarazioni = ['auth_time' => time()];
        $this->get($this->ritornoOidc($this->from('https://estraneo.it/x')->get('/profilo/oidc/conferma')))->assertRedirect(route('profile.show'));
    }

    public function test_non_ci_si_scollega_dall_unico_servizio_con_cui_si_entra(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete('/profilo/oidc')->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertSame(self::SUB, $this->utente->fresh()->oidc_sub);
        $this->get('/profilo')->assertOk()->assertDontSee('name="current_password"', false)->assertSee('Entri senza password')->assertSee('unico servizio con cui entri')->assertDontSee('Conferma con Faro ID');

        // Con un secondo servizio attivo e collegato sì
        config(['services.google' => ['client_id' => 'prova.apps', 'client_secret' => Crypt::encryptString('segreto'), 'domini' => 'faro.it']]);
        $this->utente->forceFill(['google_sub' => '123'])->save();
        // Il codice o una conferma vecchia non bastano: serve l'accesso rifatto
        $this->delete('/profilo/oidc')->assertSessionHas('error', 'Prima di collegare o scollegare un account conferma la tua identità con Faro ID.');
        $this->get('/profilo')->assertSee('Conferma con Faro ID')->assertDontSee('Scollegare l');
        $this->dichiarazioni = ['auth_time' => time()];
        $this->get($this->ritornoOidc($this->from('/profilo')->get('/profilo/oidc/conferma')))->assertRedirect('/profilo');
        $this->get('/profilo')->assertSee('Scollegare l');
        $this->delete('/profilo/oidc')->assertSessionHas('success');
        $this->assertNull($this->utente->fresh()->oidc_sub);
    }

    public function test_con_il_solo_google_si_collegano_altri_account_dopo_la_verifica_in_due_passaggi(): void
    {
        $this->conGoogle();
        $this->accendiOidc();
        // La conferma di Google non prova un accesso nuovo: qui non vale
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/profilo/oidc/collega')->assertRedirect('/profilo')->assertSessionHas('error', 'Prima di collegare o scollegare un account attiva la verifica in due passaggi.');
        $this->get('/profilo')->assertOk()->assertDontSee('Collega account Faro ID');

        $this->conDoppioFattore();
        $this->get('/profilo')->assertOk()->assertSee('Collega account Faro ID');
        $this->get('/profilo/oidc/collega')->assertOk()->assertSee('id="prosegui"', false);
    }

    public function test_super_admin_e_staff_bloccati_senza_2fa_possono_confermare(): void
    {
        config(['sicurezza.super_admin_2fa_obbligatoria' => true]);
        $this->utente->forceFill(['ruolo' => Utente::RUOLO_SUPER_ADMIN])->save();

        $this->get('/dashboard')->assertRedirect(route('profile.show'));
        $this->dichiarazioni = ['auth_time' => time()];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/conferma')))->assertSessionHas('auth.password_confirmed_at');
        $this->post(route('two-factor.enable'))->assertSessionHas('status', 'two-factor-authentication-enabled');
    }

    public function test_servizio_spento_lo_dice(): void
    {
        config(['services.oidc.client_id' => null]);
        $this->get(route('password.confirm'))->assertOk()->assertSee('il servizio con cui entri è spento');
        $this->assertSame([], app(SenzaPassword::class)->servizi($this->utente));
    }

    public function test_se_il_provider_non_risponde_la_conferma_torna_al_profilo_con_il_motivo(): void
    {
        $this->scoperta = ['issuer' => 'https://un-altro.it/'];
        $this->get('/profilo/oidc/conferma')->assertRedirect(route('profile.show'))->assertSessionHas('error');
        $this->assertStringContainsString('Faro ID', session('error'));
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
    }

    public function test_google_non_conferma_piu_se_intanto_la_verifica_e_stata_attivata(): void
    {
        $this->conGoogle();
        $this->app->instance(AccessoGoogle::class, new class(app(ClienteGoogle::class), $this->utente->id) extends AccessoGoogle
        {
            public function __construct(ClienteGoogle $cliente, private readonly string $utente)
            {
                parent::__construct($cliente);
            }

            public function identita(Request $request): array
            {
                return ['sub' => '123', 'email' => '', 'azione' => 'conferma', 'utente' => $this->utente, 'invito' => null, 'sessione' => null];
            }
        });

        $this->conDoppioFattore();
        $this->get(route('google.completa'))->assertRedirect(route('profile.show'))->assertSessionHas('error', 'Con Google non puoi più confermare la tua identità: usa il codice dell\'app di verifica.');
        $this->assertFalse(session()->has('auth.password_confirmed_at'));

        // Prima di attivarla, lo stesso ritorno vale
        $this->utente->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->get(route('google.completa'))->assertSessionHas('auth.password_confirmed_at');
    }

    public function test_un_segreto_che_non_si_legge_vale_come_codice_sbagliato(): void
    {
        $this->conDoppioFattore();
        $this->mock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(false));
        // Per esempio dopo un cambio di APP_KEY
        $this->utente->forceFill(['two_factor_secret' => 'non-cifrato'])->save();
        app(SenzaPassword::class)->confermata($this->richiesta(), $this->utente, true);
        $this->post(route('esportazione.store'), ['codice' => '123456'])->assertSessionHasErrors('codice');
        $this->assertStringContainsString('Codice non corretto', session('errors')->first('codice'));
    }

    private function richiesta(): Request
    {
        $richiesta = Request::create('/');
        $richiesta->setLaravelSession($this->app['session.store']);

        return $richiesta;
    }

    public function test_codice_di_recupero_con_spazi_e_tentativi_limitati(): void
    {
        $this->conGoogle();
        $this->conDoppioFattore();
        $this->utente->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['abcdefghij-1234567890', 'klmnopqrst-1234567890']))])->save();
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('conferma.codice'), ['codice' => 'sbagliato-0000'.$i])->assertSessionHasErrors(['codice' => 'Codice di recupero non corretto o già usato.']);
        }
        $this->post(route('conferma.codice'), ['codice' => 'abcdefghij-1234567890'])->assertSessionHasErrors(['codice' => 'Troppi tentativi: riprova tra qualche minuto.']);
        $this->assertContains('abcdefghij-1234567890', $this->utente->fresh()->recoveryCodes());

        $this->travel(11)->minutes();
        $this->post(route('conferma.codice'), ['codice' => " abcdefghij-1234567890\n"])->assertSessionHasNoErrors()->assertSessionHas('auth.password_confirmed_at');
        $this->assertNotContains('abcdefghij-1234567890', $this->utente->fresh()->recoveryCodes());
    }

    public function test_i_codici_di_recupero_non_arrivano_alla_pagina_prima_della_conferma(): void
    {
        $this->conDoppioFattore();
        $this->utente->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['abcdefghij-1234567890']))])->save();
        $this->get('/profilo')->assertOk()->assertViewHas('codiciNascosti', true)->assertViewHas('recoveryCodes', [])->assertDontSee('abcdefghij-1234567890');
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/profilo')->assertOk()->assertViewHas('recoveryCodes', ['abcdefghij-1234567890'])->assertSee('abcdefghij-1234567890');
        // Senza doppio fattore non ce ne sono da mostrare
        $this->utente->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->get('/profilo')->assertOk()->assertViewHas('recoveryCodes', []);
    }
}
