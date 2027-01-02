<?php

namespace Tests\Feature\Accesso;

use App\Http\Requests\AreaSoci\LoginSocioRequest;
use App\Mail\AccountCollegatoSocioMail;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Esportazione\MappaDati;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Settings\AccessoSettings;
use Illuminate\Auth\Events\Failed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Auth\ProviderOidcFinto;
use Tests\TestCase;

/** I soci entrano nell'area soci con il provider OpenID Connect dell'installazione (#500). */
class OidcSociTest extends TestCase
{
    use ProviderOidcFinto, RefreshDatabase;

    private const COLLEGATO = ['oidc_issuer' => self::ISSUER, 'oidc_sub' => self::SUB, 'oidc_email' => 'ada@faro.it'];

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
        $this->accendiOidc();
        $this->dichiarazioni = ['email' => 'ada@faro.it'];
        $this->associazione = $this->nuovaAssociazione();
        $this->socio = $this->nuovoSocio($this->associazione);
    }

    private function nuovaAssociazione(bool $accesa = true): Associazione
    {
        $associazione = Associazione::factory()->create();
        AccessoSettings::per($associazione)->aggiorna(['oidc' => $accesa]);

        return $associazione;
    }

    private function nuovoSocio(Associazione $associazione): Socio
    {
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $socio->forceFill(['password_hash' => Hash::make('segreta-123')])->save();

        return $socio->fresh();
    }

    private function collegato(Socio $socio): Socio
    {
        $socio->forceFill(self::COLLEGATO)->saveQuietly();

        return $socio;
    }

    /** @return TestResponse<Response> */
    private function entra(): TestResponse
    {
        return $this->get($this->ritornoOidc($this->get(route('area-soci.oidc.entra'))));
    }

    /** @return TestResponse<Response> */
    private function collega(Socio $socio): TestResponse
    {
        $this->actingAs($socio, 'socio');

        return $this->get($this->ritornoOidc($this->post(route('area-soci.oidc.collega'), ['password' => 'segreta-123'])->assertOk()));
    }

    private function esci(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    public function test_dal_profilo_si_collega_e_poi_si_entra(): void
    {
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.profilo'))->assertOk()->assertSee('Collega Faro ID');
        $this->collega($this->socio)->assertRedirect(route('area-soci.profilo').'#oidc')->assertSessionHas('success');

        $this->assertSame(self::COLLEGATO, $this->socio->fresh()->only(array_keys(self::COLLEGATO)));
        Mail::assertSent(AccountCollegatoSocioMail::class, fn (AccountCollegatoSocioMail $m): bool => $m->hasTo($this->socio->email) && str_contains($m->render(), 'Faro ID ada@faro.it'));
        $this->assertTrue(Activity::query()->where('log_name', 'sicurezza')->where('description', 'like', 'Il socio ha collegato%')->sole()->subject->is($this->socio));
        $this->get(route('area-soci.profilo'))->assertSee('ada@faro.it')->assertSee('Scollega Faro ID');

        $this->esci();
        $this->get(route('area-soci.login'))->assertSee('Accedi con Faro ID');
        $this->entra()->assertRedirect(route('area-soci.dashboard'));
        $this->assertAuthenticatedAs($this->socio, 'socio');
        $this->assertGuest('web');
        $this->get(route('area-soci.dashboard'))->assertOk();
    }

    public function test_per_collegare_serve_la_password(): void
    {
        $this->actingAs($this->socio, 'socio');
        foreach ([[], ['password' => 'sbagliata']] as $dati) {
            $this->post(route('area-soci.oidc.collega'), $dati)->assertSessionHasErrors('oidc');
        }
        $this->assertNull($this->socio->fresh()->oidc_sub);
    }

    public function test_entrare_con_il_provider_non_vale_come_conferma_dell_identita(): void
    {
        $this->collegato($this->socio);
        $this->entra()->assertRedirect(route('area-soci.dashboard'));

        $this->delete(route('area-soci.oidc.scollega'))->assertSessionHasErrors('oidc');
        $this->assertNotNull($this->socio->fresh()->oidc_sub);
        $this->delete(route('area-soci.oidc.scollega'), ['password' => 'segreta-123'])->assertSessionHasNoErrors();
        $this->assertSame(Socio::SENZA_OIDC, $this->socio->fresh()->only(array_keys(self::COLLEGATO)));
    }

    public function test_la_stessa_email_non_basta(): void
    {
        $this->dichiarazioni = ['email' => $this->socio->email, 'email_verified' => true];
        Event::fake([Failed::class]);

        $this->entra()->assertRedirect(route('area-soci.login'))->assertSessionHasErrors('oidc');
        $this->assertGuest('socio');
        Event::assertDispatched(Failed::class, fn (Failed $f): bool => $f->guard === 'socio' && $f->user === null);
    }

    public function test_un_sub_diverso_solo_per_le_maiuscole_non_entra(): void
    {
        $this->collegato($this->socio);
        $this->dichiarazioni['sub'] = strtoupper(self::SUB);

        $this->entra()->assertSessionHasErrors('oidc');
        $this->assertGuest('socio');
    }

    public function test_spento_non_si_vede_e_non_si_usa(): void
    {
        AccessoSettings::per($this->associazione)->aggiorna(['oidc' => false]);
        $this->get(route('area-soci.login'))->assertDontSee('Accedi con Faro ID');
        $this->get(route('area-soci.oidc.entra'))->assertNotFound();
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.profilo'))->assertOk()->assertDontSee('Collega Faro ID');
        $this->post(route('area-soci.oidc.collega'), ['password' => 'segreta-123'])->assertNotFound();
        $this->esci();

        // Acceso altrove: il pulsante c'è, ma chi è di questa associazione non entra
        $this->nuovaAssociazione();
        $this->collegato($this->socio);
        $this->entra()->assertSessionHasErrors('oidc');
        $this->assertGuest('socio');

        // Chi era collegato può comunque togliersi
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.profilo'))->assertSee('Scollega Faro ID');
    }

    public function test_senza_provider_configurato_non_c_e_niente(): void
    {
        config(['services.oidc.client_id' => null]);

        $this->get(route('area-soci.login'))->assertOk()->assertDontSee('Accedi con');
        $this->get(route('area-soci.oidc.entra'))->assertNotFound();
    }

    public function test_se_il_provider_non_risponde_si_torna_all_accesso(): void
    {
        $this->scoperta = ['issuer' => 'https://altro.faro.it'];

        $this->get(route('area-soci.oidc.entra'))->assertRedirect(route('area-soci.login'))->assertSessionHasErrors('oidc');
    }

    public function test_se_cambia_provider_il_vecchio_collegamento_non_apre(): void
    {
        $this->collegato($this->socio)->forceFill(['oidc_issuer' => 'https://vecchio.faro.it'])->saveQuietly();

        $this->entra()->assertSessionHasErrors('oidc');
        $this->assertGuest('socio');
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.profilo'))->assertSee('non vale più');
    }

    public function test_i_gruppi_dello_staff_non_valgono_per_i_soci_ma_per_il_pannello_si(): void
    {
        config(['services.oidc.gruppi' => 'direttivo']);
        $this->collegato($this->socio);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->forceFill(['oidc_issuer' => self::ISSUER, 'oidc_sub' => self::SUB])->save();

        $this->entra()->assertRedirect(route('area-soci.dashboard'));
        $this->assertAuthenticatedAs($this->socio, 'socio');
        // Lo stesso account è anche di un operatore: dall'area soci il pannello non si apre
        $this->assertGuest('web');

        $this->esci();
        $this->get($this->ritornoOidc($this->get(route('oidc.accedi'))))->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->assertGuest('socio');
    }

    public function test_con_il_pannello_aperto_si_arriva_lo_stesso_nell_area_soci(): void
    {
        $this->collegato($this->socio);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($operatore, 'web');

        $this->entra()->assertRedirect(route('area-soci.dashboard'));
        $this->assertAuthenticatedAs($this->socio, 'socio');
        $this->assertAuthenticatedAs($operatore, 'web');
    }

    public function test_con_due_schede_il_socio_resta_nell_area_soci(): void
    {
        $this->collegato($this->socio);
        $prima = $this->ritornoOidc($this->get(route('area-soci.oidc.entra')));
        $seconda = $this->ritornoOidc($this->get(route('area-soci.oidc.entra')));

        $this->get($seconda)->assertRedirect(route('area-soci.dashboard'));
        $this->get($prima)->assertRedirect(route('area-soci.dashboard'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->socio, 'socio');
        $this->assertGuest('web');
    }

    public function test_senza_una_richiesta_chi_non_e_socio_torna_al_login_del_pannello(): void
    {
        $this->get('/accesso/oidc/completa?code=x&state=x')->assertRedirect('/login');
    }

    public function test_la_scelta_ricontrolla_il_collegamento(): void
    {
        $this->collegato($this->socio);
        $scollegato = $this->collegato($this->nuovoSocio($this->nuovaAssociazione()));
        $altroAccount = $this->collegato($this->nuovoSocio($this->nuovaAssociazione()));
        $spento = $this->collegato($this->nuovoSocio($associazione = $this->nuovaAssociazione()));

        foreach ([$scollegato, $altroAccount, $spento] as $scelto) {
            $this->entra()->assertRedirect(route('area-soci.login'));
            match ($scelto) {
                $scollegato => $scelto->forceFill(Socio::SENZA_OIDC)->saveQuietly(),
                $altroAccount => $scelto->forceFill(['oidc_sub' => 'un-altro'])->saveQuietly(),
                $spento => AccessoSettings::per($associazione)->aggiorna(['oidc' => false]),
            };
            $this->post(route('area-soci.login.attempt'), ['socio_scelto' => $scelto->id])->assertSessionHasErrors('email');
            $this->assertGuest('socio');
        }
    }

    public function test_chi_e_socio_di_piu_associazioni_sceglie(): void
    {
        $altra = $this->nuovaAssociazione();
        $spenta = $this->nuovaAssociazione(false);
        $this->collegato($this->socio);
        $secondo = $this->collegato($this->nuovoSocio($altra));
        $this->collegato($this->nuovoSocio($spenta));

        $this->entra()->assertRedirect(route('area-soci.login'));
        $this->assertGuest('socio');
        $this->assertEqualsCanonicalizing([$this->socio->id, $secondo->id], session(LoginSocioRequest::SESSIONE_SCELTA)['ids']);
        $this->get(route('area-soci.login'))->assertSee('Il tuo account Faro ID è collegato in più associazioni')->assertSee($altra->nome)->assertDontSee($spenta->nome);
        $this->post(route('area-soci.login.attempt'), ['socio_scelto' => $secondo->id])->assertRedirect(route('area-soci.dashboard'));
        $this->assertAuthenticatedAs($secondo, 'socio');
    }

    public function test_nella_stessa_associazione_un_account_apre_una_sola_scheda(): void
    {
        $this->collegato($this->socio);
        $altro = $this->nuovoSocio($this->associazione);

        $this->collega($altro)->assertRedirect(route('area-soci.profilo').'#oidc')->assertSessionHasErrors('oidc');
        $this->assertNull($altro->fresh()->oidc_sub);
        Mail::assertNothingSent();
    }

    public function test_il_ritorno_vale_solo_per_chi_ha_chiesto_di_collegare(): void
    {
        $this->actingAs($this->socio, 'socio');
        $ritorno = $this->ritornoOidc($this->post(route('area-soci.oidc.collega'), ['password' => 'segreta-123']));
        $altro = $this->nuovoSocio($this->associazione);
        $this->actingAs($altro, 'socio')->get($ritorno)->assertSessionHasErrors('oidc');

        $this->assertNull($altro->fresh()->oidc_sub);
        $this->assertNull($this->socio->fresh()->oidc_sub);
        // Ogni ritorno vale una volta sola
        $this->actingAs($this->socio, 'socio')->get($ritorno);
        $this->assertNull($this->socio->fresh()->oidc_sub);
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function cambiNelMezzo(): array
    {
        return ['password' => [['password_hash' => 'Grandine-Specchio-Tutto-48']], 'email' => [['email' => 'altra@faro.it']], 'stato' => [['stato' => Socio::STATO_RADIATO]]];
    }

    /** @param  array<string, ?string>  $cambio */
    #[DataProvider('cambiNelMezzo')]
    public function test_un_collegamento_cominciato_prima_di_un_cambio_non_si_completa(array $cambio): void
    {
        $this->actingAs($this->socio, 'socio');
        $ritorno = $this->ritornoOidc($this->post(route('area-soci.oidc.collega'), ['password' => 'segreta-123']));
        Socio::allTenants()->findOrFail($this->socio->id)->forceFill($cambio)->save();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->socio->fresh(), 'socio');

        $this->get($ritorno)->assertSessionHasErrors('oidc');
        $this->assertNull($this->socio->fresh()->oidc_sub);
        Mail::assertNotSent(AccountCollegatoSocioMail::class);
    }

    public function test_un_cambio_di_password_toglie_anche_un_collegamento_fatto_nel_frattempo(): void
    {
        $lettaPrima = Socio::allTenants()->findOrFail($this->socio->id);
        $this->collegato($this->socio);

        $lettaPrima->forceFill(['password_hash' => 'Grandine-Specchio-Tutto-48'])->save();

        $this->assertNull($this->socio->fresh()->oidc_sub);
    }

    public function test_annullando_sul_provider_si_torna_all_accesso_dei_soci(): void
    {
        $ritorno = $this->ritornoOidc($this->get(route('area-soci.oidc.entra')), ['error' => 'access_denied']);

        $this->get($ritorno)->assertRedirect(route('area-soci.login'))->assertSessionHasErrors('oidc');
    }

    /** @return array<string, array{array<string, ?string>, bool}> */
    public static function cambi(): array
    {
        return [
            'password nuova' => [['password_hash' => 'Grandine-Specchio-Tutto-48'], false],
            'password azzerata' => [['password_hash' => null], false],
            'email' => [['email' => 'altra@faro.it'], false],
            'radiato' => [['stato' => Socio::STATO_RADIATO], false],
            'sospeso' => [['stato' => Socio::STATO_SOSPESO], true],
            'telefono' => [['telefono' => '3331234567'], true],
        ];
    }

    /** @param  array<string, ?string>  $cambio */
    #[DataProvider('cambi')]
    public function test_il_collegamento_cade_quando_deve(array $cambio, bool $resta): void
    {
        $this->collegato($this->socio)->forceFill($cambio)->save();

        $this->assertSame($resta ? self::COLLEGATO : Socio::SENZA_OIDC, $this->socio->fresh()->only(array_keys(self::COLLEGATO)));
        $this->entra();
        $this->assertSame($resta, auth('socio')->check());
    }

    public function test_nel_cestino_l_account_si_libera_per_una_scheda_nuova(): void
    {
        $this->collegato($this->socio)->delete();
        $nuovo = $this->nuovoSocio($this->associazione);

        $this->collega($nuovo)->assertSessionHasNoErrors();
        $this->assertSame(self::SUB, $nuovo->fresh()->oidc_sub);
        Socio::allTenants()->withTrashed()->findOrFail($this->socio->id)->restore();
        $this->assertNull($this->socio->fresh()->oidc_sub);
    }

    public function test_unendo_due_schede_l_account_della_doppia_si_scollega(): void
    {
        $doppia = $this->collegato($this->nuovoSocio($this->associazione));
        $esito = app(MergeSociService::class)->merge($this->socio, $doppia);

        $this->assertNull($this->socio->fresh()->oidc_sub);
        $this->assertNull(Socio::allTenants()->withTrashed()->find($doppia->id)?->oidc_sub);
        $this->assertStringContainsString('è stato scollegato', implode(' ', $esito['avvisi']));
    }

    public function test_l_operatore_puo_solo_togliere(): void
    {
        $this->collegato($this->socio);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])->get(route('soci.show', $this->socio))->assertOk()->assertSee('Scollega Faro ID');
        $this->delete(route('soci.oidc.scollega', $this->socio))->assertRedirect(route('soci.show', $this->socio));
        $this->assertNull($this->socio->fresh()->oidc_sub);
        $this->assertTrue(Activity::query()->where('description', 'like', 'Scollegato l\'account%')->sole()->causer->is($admin));
        $this->get(route('soci.show', $this->socio))->assertDontSee('Scollega Faro ID');
    }

    public function test_un_operatore_di_un_altra_associazione_non_lo_tocca(): void
    {
        $this->collegato($this->socio);
        $altra = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);

        $this->actingAs($admin)->withSession(['associazione_id' => $altra->id])->delete(route('soci.oidc.scollega', $this->socio))->assertNotFound();
        $this->assertSame(self::SUB, $this->socio->fresh()->oidc_sub);
    }

    public function test_si_accende_dalle_configurazioni(): void
    {
        AccessoSettings::per($this->associazione)->aggiorna(['oidc' => false]);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->get(route('configurazioni.index', ['section' => 'accesso']))->assertSee('Permetti ai soci di entrare con Faro ID')->assertDontSee('il provider non è configurato');
        $this->post(route('configurazioni.accesso'), ['oidc' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(AccessoSettings::per($this->associazione->fresh())->oidc);
        $this->post(route('configurazioni.accesso'), [])->assertSessionHasNoErrors();
        $this->assertFalse(AccessoSettings::per($this->associazione->fresh())->oidc);

        config(['services.oidc.client_id' => null]);
        $this->get(route('configurazioni.index', ['section' => 'accesso']))->assertSee('il provider non è configurato');
    }

    public function test_il_collegamento_resta_fuori_da_esportazione_registro_e_risposte(): void
    {
        $this->collegato($this->socio);
        $this->socio->update(['telefono' => '3331234567']);

        $this->assertSame([], array_diff(array_keys(self::COLLEGATO), MappaDati::SEGRETE['soci']));
        $this->assertSame([], array_intersect(array_keys(self::COLLEGATO), array_keys($this->socio->fresh()->toArray())));
        $this->assertStringNotContainsString(self::SUB, (string) Activity::query()->get()->toJson());
    }

    public function test_il_socio_lo_trova_nei_suoi_dati_e_l_anonimizzazione_lo_toglie(): void
    {
        $this->collegato($this->socio);

        $this->assertSame([['servizio' => self::ISSUER, 'email' => 'ada@faro.it']], app(DatiPersonali::class)->socio($this->socio)['accesso_esterno']);

        app(AnonimizzaSocio::class)->riduci($this->socio);
        $this->assertSame(Socio::SENZA_OIDC, Socio::allTenants()->withTrashed()->findOrFail($this->socio->id)->only(array_keys(self::COLLEGATO)));
    }

    public function test_l_avviso_e_tradotto(): void
    {
        $this->assertStringContainsString('was linked to sign in', (new AccountCollegatoSocioMail($this->socio, 'Faro ID'))->locale('en')->render());
    }
}
