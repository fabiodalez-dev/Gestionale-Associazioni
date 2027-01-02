<?php

namespace Tests\Feature\Accesso;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Accesso\OidcSoci;
use App\Services\Accesso\SessioniOidcSoci;
use App\Settings\AccessoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Auth\ProviderOidcFinto;
use Tests\TestCase;

/** Chi esce dal provider esce anche dall'area soci aperta da lì (#500). */
class UscitaSociDalProviderTest extends TestCase
{
    use ProviderOidcFinto, RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->accendiOidc();
        $this->socio = $this->nuovoSocio();
    }

    private function nuovoSocio(): Socio
    {
        $associazione = Associazione::factory()->create();
        AccessoSettings::per($associazione)->aggiorna(['oidc' => true]);
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO, 'email' => 'ada@faro.it']);
        $socio->forceFill(['password_hash' => Hash::make('segreta-123')])->save();
        $socio->forceFill(['oidc_issuer' => self::ISSUER, 'oidc_sub' => self::SUB])->saveQuietly();

        return $socio->fresh();
    }

    private function entra(?string $sid): void
    {
        $this->dichiarazioni = $sid === null ? [] : ['sid' => $sid];
        $this->get($this->ritornoOidc($this->get(route('area-soci.oidc.entra'))))->assertRedirect();
        $this->dichiarazioni = [];
    }

    /** @param  array<string, mixed>  $sopra */
    private function esceDalProvider(array $sopra): void
    {
        $avviso = $this->firma($sopra + ['nonce' => null, 'iat' => time(), 'exp' => time() + 120, 'jti' => (string) Str::uuid(), 'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []]]);
        $this->post('/accesso/oidc/uscita', ['logout_token' => $avviso])->assertOk();
    }

    private function assertAperta(bool $aperta): void
    {
        $risposta = $this->get(route('area-soci.profilo'));
        $aperta ? $risposta->assertOk() : $risposta->assertRedirect(route('area-soci.login'));
        $this->assertSame($aperta, auth('socio')->check());
    }

    /** Il socio si rilegge dal database. Una richiesta vera riparte sempre dalla guard predefinita. */
    private function nuovaRichiesta(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
    }

    /** @return array<string, array{?string, array<string, ?string>, bool}> sid dell'accesso, avviso, se resta aperta */
    public static function avvisi(): array
    {
        return [
            'la stessa sessione' => ['A', ['sid' => 'A'], false],
            'la stessa sessione, senza dire chi' => ['A', ['sid' => 'A', 'sub' => null], false],
            'un\'altra sessione' => ['A', ['sid' => 'B'], true],
            'uscito da tutto' => ['A', [], false],
            'sessione di cui non sappiamo il sid' => [null, ['sid' => 'B'], false],
            'uscito da tutto, senza sid' => [null, [], false],
            'un\'altra persona' => ['A', ['sub' => 'altra'], true],
        ];
    }

    /** @param  array<string, ?string>  $avviso */
    #[DataProvider('avvisi')]
    public function test_si_chiude_solo_cio_che_il_provider_dice(?string $sid, array $avviso, bool $restaAperta): void
    {
        $this->entra($sid);
        $this->assertAperta(true);

        $this->esceDalProvider($avviso);
        $this->assertAperta($restaAperta);
    }

    public function test_chi_resta_sul_sito_pubblico_non_ritrova_l_area_soci_aperta(): void
    {
        $this->entra('A');
        $this->esceDalProvider([]);
        $this->get('/login')->assertOk();
        $this->assertGuest('socio');

        // L'avviso scade dopo la durata di una sessione: la porta deve essere già chiusa
        $this->travel((int) config('session.lifetime') + 10)->minutes();
        $this->assertAperta(false);
    }

    public function test_scollegato_da_altri_si_chiude_e_da_se_resta_aperta(): void
    {
        $this->entra('A');
        $this->delete(route('area-soci.oidc.scollega'), ['password' => 'segreta-123'])->assertSessionHasNoErrors();
        $this->assertNull($this->socio->fresh()->oidc_sub);
        $this->nuovaRichiesta();
        $this->assertAperta(true);

        $this->post(route('area-soci.logout'));
        $this->socio->fresh()->forceFill(['oidc_issuer' => self::ISSUER, 'oidc_sub' => self::SUB])->saveQuietly();
        $this->entra('A');
        $this->assertAperta(true);
        app(OidcSoci::class)->scollega($this->socio->fresh(), Utente::factory()->superAdmin()->create());
        $this->nuovaRichiesta();
        $this->assertAperta(false);
    }

    public function test_un_accesso_fatto_dopo_l_avviso_vale(): void
    {
        $this->entra('A');
        $this->esceDalProvider([]);
        $this->assertAperta(false);

        $this->travel(2)->seconds();
        $this->entra('B');
        $this->assertAperta(true);
    }

    public function test_un_accesso_con_la_password_resta_aperto(): void
    {
        $this->entra('A');
        $this->post(route('area-soci.logout'));
        $this->post(route('area-soci.login.attempt'), ['email' => 'ada@faro.it', 'password' => 'segreta-123'])->assertRedirect(route('area-soci.dashboard'));

        $this->esceDalProvider(['sid' => 'A']);
        $this->esceDalProvider([]);
        $this->assertAperta(true);
    }

    public function test_vale_anche_per_chi_ha_scelto_l_associazione(): void
    {
        $altro = $this->nuovoSocio();
        $this->entra('A');
        $this->assertGuest('socio');
        $this->post(route('area-soci.login.attempt'), ['socio_scelto' => $altro->id])->assertRedirect(route('area-soci.dashboard'));
        $this->assertAperta(true);

        $this->esceDalProvider(['sid' => 'A']);
        $this->assertAperta(false);
    }

    public function test_se_l_avviso_non_si_puo_ricordare_il_provider_lo_sa(): void
    {
        Cache::shouldReceive('put')->once()->andReturnFalse();
        $this->expectExceptionMessage('non si è potuta registrare');

        app(SessioniOidcSoci::class)->chiudi(self::ISSUER, self::SUB, null);
    }
}
