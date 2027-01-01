<?php

namespace Tests\Feature\Auth;

use App\Mail\Struttura\InvitoAmministratoreMail;
use App\Models\Associazione;
use App\Models\Utente;
use App\Notifications\Auth\AccountCollegatoUtente;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\InvitoStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/** Invito accettato con Google o con l'SSO, senza scegliere una password (#306). */
class InvitoConSsoTest extends TestCase
{
    use ProviderOidcFinto, RefreshDatabase;

    private Utente $utente;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        $this->accendiOidc();
        $associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id, 'email' => 'ada@faro.it', 'password_hash' => 'Cavallo-Lampada-Nuvola-73']);
    }

    /** Il link ricevuto per email. */
    private function invita(): string
    {
        $this->assertTrue(app(InvitoStaff::class)->invia($this->utente));

        return Mail::queued(InvitoAmministratoreMail::class)->last()->urlInvito;
    }

    /** Il pulsante «Collega e accedi» della pagina dell'invito. */
    private function pulsante(string $invito): string
    {
        $this->assertSame(1, preg_match('#href="([^"]+/invito/[^"]+/oidc\?[^"]+)"#', (string) $this->get($invito)->assertOk()->assertSee('Collega e accedi con Faro ID')->getContent(), $trovato));

        return html_entity_decode($trovato[1]);
    }

    public function test_dall_invito_si_collega_e_si_entra_senza_password(): void
    {
        $pulsante = $this->pulsante($this->invita());
        $this->get($this->ritornoOidc($this->get($pulsante)))->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($this->utente, 'web');
        $fresco = $this->utente->fresh();
        $this->assertSame([self::SUB, true, null], [$fresco->oidc_sub, $fresco->senza_password, $fresco->invito_token]);
        // La password di prima non apre più niente
        $this->assertFalse(Hash::check('Cavallo-Lampada-Nuvola-73', $fresco->password_hash));
        // L'avviso non parla di una password che la persona non ha
        Notification::assertSentTo($this->utente, AccountCollegatoUtente::class, fn (AccountCollegatoUtente $n, array $canali, Utente $a): bool => ! str_contains(implode(' ', $n->toMail($a)->introLines), 'password'));

        // Vale una volta sola, e poi si entra dal login
        $this->post('/logout');
        $this->get($pulsante)->assertForbidden();
        $this->get($this->ritornoOidc($this->get('/accesso/oidc')))->assertRedirect();
        $this->assertAuthenticatedAs($this->utente, 'web');
    }

    public function test_annullato_sul_provider_si_riprova_dall_email(): void
    {
        $invito = $this->invita();
        $ritorno = $this->ritornoOidc($this->get($this->pulsante($invito)));
        $this->get($ritorno.'&error=access_denied')->assertRedirect('/login')->assertSessionHasErrors(['oidc' => 'Accesso con Faro ID annullato. Per riprovare riapri il link dell\'invito ricevuto per email.']);
        $this->get($this->ritornoOidc($this->get($this->pulsante($invito))))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->utente, 'web');
    }

    public function test_link_alterato_scaduto_o_del_servizio_spento(): void
    {
        $pulsante = $this->pulsante($this->invita());
        $this->get(str_replace('/oidc?', '/google?', $pulsante))->assertForbidden();
        $this->get($pulsante.'x')->assertForbidden();
        $this->travel(61)->minutes();
        $this->get($pulsante)->assertForbidden();
        $this->travelBack();

        config(['services.oidc.client_id' => null]);
        $this->get($pulsante)->assertNotFound();
        $this->get($this->invita())->assertOk()->assertDontSee('Collega e accedi')->assertSee('name="password"', false);
    }

    public function test_invito_sostituito_o_utente_disattivato_mentre_si_era_sul_provider(): void
    {
        $ritorno = $this->ritornoOidc($this->get($this->pulsante($this->invita())));
        $this->invita();
        $this->get($ritorno)->assertRedirect('/login')->assertSessionHasErrors('oidc');

        $ritorno = $this->ritornoOidc($this->get($this->pulsante($this->invita())));
        $this->utente->fresh()->update(['attivo' => false]);
        $this->get($ritorno)->assertRedirect('/login')->assertSessionHasErrors('oidc');

        $this->assertGuest('web');
        $this->assertNull($this->utente->fresh()->oidc_sub);
        $this->assertFalse($this->utente->fresh()->senza_password);
    }

    public function test_account_gia_di_un_altro_lascia_l_invito_valido(): void
    {
        $altro = Utente::factory()->operatore()->create(['associazione_id' => $this->utente->associazione_id]);
        app(AccessoOidc::class)->collega($altro, self::SUB, '');
        $invito = $this->invita();

        $this->get($this->ritornoOidc($this->get($this->pulsante($invito))))->assertRedirect('/login')->assertSessionHasErrors(['oidc' => 'Questo account Faro ID è già collegato a un altro utente.']);
        $this->assertGuest('web');
        $this->assertTrue(Hash::check('Cavallo-Lampada-Nuvola-73', $this->utente->fresh()->password_hash));
        $this->get($invito)->assertOk();
    }

    public function test_con_un_altro_utente_aperto_nel_browser_non_si_collega(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $ritorno = $this->ritornoOidc($this->actingAs($super)->get($this->pulsante($this->invita())));

        $this->get($ritorno)->assertRedirect('/profilo')->assertSessionHas('error');
        $this->assertNull($this->utente->fresh()->oidc_sub);
        $this->assertNull($super->fresh()->oidc_sub);
    }

    public function test_chi_ha_la_verifica_in_due_passaggi_scrive_il_codice(): void
    {
        $chiave = (new Google2FA)->generateSecretKey();
        $this->utente->forceFill(['two_factor_secret' => encrypt($chiave), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();

        $this->get($this->ritornoOidc($this->get($this->pulsante($this->invita()))))->assertRedirect(route('two-factor.login'));
        $this->assertGuest('web');
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($chiave)]);
        $this->assertAuthenticatedAs($this->utente, 'web');
    }

    public function test_l_invito_con_password_funziona_ancora(): void
    {
        $invito = $this->invita();
        $this->post($invito, ['password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48'])->assertRedirect('/login');
        $this->assertFalse($this->utente->fresh()->senza_password);
        $this->post('/login', ['email' => 'ada@faro.it', 'password' => 'Grandine-Specchio-Tutto-48'])->assertRedirect('/dashboard');
    }

    public function test_l_email_dice_come_si_attiva(): void
    {
        $this->assertStringContainsString('Attiva l&#039;accesso', (new InvitoAmministratoreMail($this->utente, 'https://g.it/i'))->render());
        config(['services.oidc.client_id' => null]);
        $this->assertStringContainsString('Imposta la password', (new InvitoAmministratoreMail($this->utente, 'https://g.it/i'))->render());
    }

    public function test_se_il_provider_non_risponde_l_invito_resta_valido(): void
    {
        $pulsante = $this->pulsante($this->invita());
        $this->scoperta = ['issuer' => 'https://un-altro.it/'];
        $this->get($pulsante)->assertRedirect('/login')->assertSessionHasErrors('oidc');
        $this->assertStringContainsString('riapri il link dell\'invito', session('errors')->first('oidc'));
        $this->assertNotNull($this->utente->fresh()->invito_token);

        $this->scoperta = [];
        $this->get($this->ritornoOidc($this->get($pulsante)))->assertRedirect(route('dashboard'));
    }

    public function test_se_l_email_non_parte_lo_dice_senza_fermarsi(): void
    {
        Mail::shouldReceive('to')->once()->with('ada@faro.it')->andThrow(new RuntimeException('Server di posta assente'));
        $this->assertFalse(app(InvitoStaff::class)->invia($this->utente));
    }

    public function test_l_invito_vale_sette_giorni(): void
    {
        $invito = $this->invita();
        $this->travelTo(now()->addDays(7)->subMinute());
        $this->get($invito)->assertOk()->assertSee('name="password"', false);
        $this->travel(2)->minutes();
        $this->assertNotSame(200, $this->get($invito)->getStatusCode());
        $this->post($invito, ['password' => 'Grandine-Specchio-Tutto-48', 'password_confirmation' => 'Grandine-Specchio-Tutto-48']);
        $this->assertNotNull($this->utente->fresh()->invito_token);
    }
}
