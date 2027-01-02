<?php

namespace Tests\Feature\Auth;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\SenzaPassword;
use Database\Seeders\RolesSeeder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Filtro facoltativo sui gruppi del provider OpenID Connect (#377). */
class GruppiOidcTest extends TestCase
{
    use EnvDiProva, ProviderOidcFinto, RefreshDatabase;

    private Utente $utente;

    private TestResponse $ritorno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->accendiOidc();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => Associazione::factory()->create()->id, 'email' => 'ada@faro.it']);
        app(AccessoOidc::class)->collega($this->utente, self::SUB, '');
    }

    private function filtro(?string $gruppi, ?string $dichiarazione = null, ?string $scope = null): void
    {
        config(['services.oidc.gruppi' => $gruppi, 'services.oidc.dichiarazione_gruppi' => $dichiarazione, 'services.oidc.scope' => $scope]);
    }

    /** @param  array<string, mixed>  $dichiarazioni */
    private function entra(array $dichiarazioni): bool
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->dichiarazioni = $dichiarazioni;
        $this->ritorno = $this->get($this->ritornoOidc($this->get('/accesso/oidc')));

        return auth('web')->check();
    }

    /** Il motivo del rifiuto mostrato nella pagina di accesso. */
    private function errore(): string
    {
        $this->ritorno->assertSessionHasErrors('oidc');

        return session('errors')->first('oidc');
    }

    public function test_senza_filtro_entra_chi_e_collegato_qualunque_gruppo_abbia(): void
    {
        foreach ([null, '', ' , '] as $vuoto) {
            $this->filtro($vuoto);
            $this->assertTrue($this->entra([]));
            $this->assertTrue($this->entra(['groups' => ['altro']]));
        }
    }

    public function test_con_il_filtro_basta_un_gruppo_scritto_uguale(): void
    {
        $this->filtro('gestionale-staff, direttivo');

        $this->assertTrue($this->entra(['groups' => ['volontari', 'direttivo']]));
        foreach ([['volontari'], [], ['Direttivo'], ['direttivo-ospiti'], [['direttivo']]] as $gruppi) {
            $this->assertFalse($this->entra(['groups' => $gruppi]), (string) json_encode($gruppi));
            $this->assertStringContainsString('non è in un gruppo', $this->errore());
        }
    }

    public function test_una_dichiarazione_mancante_o_strana_non_apre_e_lo_dice_a_chi_gestisce(): void
    {
        $this->filtro('direttivo');
        $avvisi = [];
        Log::listen(function ($m) use (&$avvisi): void {
            $avvisi[] = $m->message;
        });

        foreach (['manca' => [], 'non è un elenco' => ['groups' => 'direttivo'], 'elenco' => ['groups' => ['direttivo' => ['x' => 1]]]] as $motivo => $dichiarazioni) {
            $avvisi = [];
            $this->assertFalse($this->entra($dichiarazioni));
            $this->assertStringContainsString('non dice di quali gruppi', $this->errore());
            $this->assertStringContainsString($motivo, implode(' ', $avvisi));
        }
    }

    public function test_i_ruoli_di_zitadel_valgono_come_gruppi(): void
    {
        $ruoli = 'urn:zitadel:iam:org:project:194202660604641538:roles';
        $this->filtro('gestionale-staff, 123', $ruoli);
        $organizzazione = ['194202660604641537' => 'faro.zitadel.cloud'];

        $this->assertTrue($this->entra([$ruoli => ['volontari' => $organizzazione, 'gestionale-staff' => $organizzazione]]));
        // Un ruolo fatto di sole cifre in PHP diventa una chiave numerica
        $this->assertTrue($this->entra([$ruoli => ['123' => $organizzazione]]));

        foreach ([['volontari' => $organizzazione], ['Gestionale-staff' => $organizzazione], (object) []] as $altri) {
            $this->assertFalse($this->entra([$ruoli => $altri]), (string) json_encode($altri));
            $this->assertStringContainsString('non è in un gruppo', $this->errore());
        }
    }

    public function test_un_oggetto_che_non_e_dei_ruoli_di_zitadel_non_apre(): void
    {
        $this->filtro('direttivo');

        foreach ([['direttivo' => true], ['direttivo' => 'faro.it'], ['direttivo' => (object) []], ['direttivo' => ['faro.it']], ['direttivo' => ['1' => 'faro.it', '2' => 7]],
            ['direttivo' => ['1' => 'faro.it'], 'altro' => 1]] as $strani) {
            $this->assertFalse($this->entra(['groups' => $strani]), (string) json_encode($strani));
            $this->assertStringContainsString('non dice di quali gruppi', $this->errore());
        }
    }

    public function test_dichiarazione_e_scope_si_scelgono(): void
    {
        $this->filtro('direttivo', 'roles', 'profile  groups email');

        $this->assertTrue($this->entra(['roles' => ['direttivo'], 'groups' => []]));
        $this->assertSame('openid email profile groups', $this->richiestaOidc['scope']);
        $this->assertFalse($this->entra(['groups' => ['direttivo']]));

        // Il filtro da solo non aggiunge scope: Keycloak rifiuta quelli che non conosce
        $this->filtro('direttivo');
        $this->entra(['groups' => ['direttivo']]);
        $this->assertSame('openid email', $this->richiestaOidc['scope']);
    }

    public function test_chi_viene_rifiutato_al_login_resta_tra_gli_accessi_falliti(): void
    {
        $this->filtro('direttivo');
        Event::fake([Failed::class]);

        // Se il provider non manda i gruppi la persona non ha sbagliato niente
        foreach ([[], ['groups' => 'volontari']] as $malfatte) {
            $this->assertFalse($this->entra($malfatte));
        }
        Event::assertNotDispatched(Failed::class);

        $this->entra(['groups' => ['volontari']]);

        Event::assertDispatchedTimes(Failed::class, 1);
        Event::assertDispatched(Failed::class, fn (Failed $e): bool => $e->user?->is($this->utente) === true && $e->credentials === ['email' => 'ada@faro.it']);
    }

    public function test_il_filtro_vale_anche_per_collegare_e_confermare(): void
    {
        $this->filtro('direttivo');
        Event::fake([Failed::class]);
        $altra = Utente::factory()->operatore()->create(['associazione_id' => $this->utente->associazione_id]);
        $this->actingAs($altra)->withSession(['auth.password_confirmed_at' => time()]);
        $this->dichiarazioni = ['sub' => 'altra', 'groups' => ['volontari']];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/collega')))->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertNull($altra->fresh()->oidc_sub);

        $this->utente->forceFill(['senza_password' => true])->save();
        $this->actingAs($this->utente->fresh());
        $this->dichiarazioni = ['auth_time' => time(), 'groups' => ['volontari']];
        $this->get($this->ritornoOidc($this->get('/profilo/oidc/conferma')))->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertFalse(session()->has(SenzaPassword::SESSIONE));

        // Chi è già dentro non ha fallito un accesso
        Event::assertNotDispatched(Failed::class);
    }

    /**
     * Con «Solo SSO» acceso un gruppo scritto male chiuderebbe fuori tutti.
     *
     * @return array<string, array{array{?string, ?string, ?string}, array{?string, ?string, ?string}, bool}>
     */
    public static function cambi(): array
    {
        return [
            'uguale' => [['a,b', null, null], ['b, a', 'groups', ''], true],
            'filtro svuotato' => [['a', null, null], ['', 'roles', null], true],
            'un gruppo in più' => [['a', null, null], ['a,b', null, null], true],
            'filtro acceso' => [[null, null, null], ['a', null, null], false],
            'un gruppo tolto' => [['a,b', null, null], ['a', null, null], false],
            'un gruppo riscritto' => [['a', null, null], ['A', null, null], false],
            'altra dichiarazione' => [['a', null, null], ['a', 'roles', null], false],
            'altra dichiarazione senza filtro' => [[null, null, null], [null, 'roles', null], true],
            'altri scope' => [[null, null, null], [null, null, 'profile'], false],
        ];
    }

    /**
     * @param  array{?string, ?string, ?string}  $prima
     * @param  array{?string, ?string, ?string}  $dopo
     */
    #[DataProvider('cambi')]
    public function test_quali_cambi_lasciano_entrare_chi_entrava(array $prima, array $dopo, bool $entra): void
    {
        $this->filtro(...$prima);
        $allora = app(AccessoOidc::class)->configurazione();
        $this->filtro(...$dopo);

        $this->assertSame($entra, app(AccessoOidc::class)->comeAllora($allora));
    }

    /** Le prove fatte prima dell'aggiornamento non hanno il filtro nella sessione. */
    public function test_una_prova_di_prima_vale_come_senza_filtro(): void
    {
        $allora = app(AccessoOidc::class)->configurazione();
        unset($allora['filtro']);

        $this->assertTrue(app(AccessoOidc::class)->comeAllora($allora));
        $this->filtro('direttivo');
        $this->assertFalse(app(AccessoOidc::class)->comeAllora($allora));
    }

    public function test_con_solo_sso_acceso_il_filtro_non_si_accende_dalla_pagina(): void
    {
        $this->preparaEnv();
        $super = Utente::factory()->superAdmin()->create();
        app(AccessoOidc::class)->scollega($this->utente);
        app(AccessoOidc::class)->collega($super, self::SUB, '');
        config(['services.oidc.client_secret' => $this->segretoNellEnv('OIDC_LOGIN_CLIENT_SECRET', 'segreto')]);
        $dati = ['OIDC_LOGIN_ISSUER' => self::ISSUER, 'OIDC_LOGIN_CLIENT_ID' => self::CLIENT, 'password' => 'password'];

        config(['sicurezza.solo_sso' => true]);
        $this->entra([]);
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_GROUPS' => 'gestionale-stff'] + $dati)->assertSessionHas('error');
        $this->assertStringContainsString('chiuderebbe fuori tutti', session('error'));
        $this->assertArrayNotHasKey('OIDC_LOGIN_GROUPS', $this->envScritto());

        // Spento «Solo SSO» si salva: resta la password
        config(['sicurezza.solo_sso' => false]);
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_GROUPS' => 'gestionale-staff', 'OIDC_LOGIN_SCOPES' => 'profile'] + $dati)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(['gestionale-staff', 'profile'], [$this->envScritto()['OIDC_LOGIN_GROUPS'], $this->envScritto()['OIDC_LOGIN_SCOPES']]);
        $this->put('/impostazioni-sistema/oidc', ['OIDC_LOGIN_SCOPES' => 'pro"file', 'OIDC_LOGIN_GROUPS_CLAIM' => 'a b'] + $dati)->assertSessionHasErrors(['OIDC_LOGIN_SCOPES', 'OIDC_LOGIN_GROUPS_CLAIM']);
    }
}
