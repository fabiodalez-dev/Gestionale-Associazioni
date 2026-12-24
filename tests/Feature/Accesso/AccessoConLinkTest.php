<?php

namespace Tests\Feature\Accesso;

use App\Mail\LinkAccessoMail;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\LinkAccesso;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\AccessoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Accesso con un link via email: monouso, a tempo, solo dove è attivo.
 */
class AccessoConLinkTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->socio = $this->socioDi($this->associazione);
        $this->attiva($this->associazione);
    }

    private function socioDi(Associazione $associazione, array $dati = []): Socio
    {
        $socio = Socio::factory()->create($dati + ['associazione_id' => $associazione->id, 'email' => 'rosa@example.test', 'stato' => Socio::STATO_ATTIVO]);
        $socio->forceFill(['password_hash' => Hash::make('segreta-123')])->save();

        return $socio;
    }

    private function attiva(Associazione $associazione): void
    {
        AccessoSettings::per($associazione)->aggiorna(['link_email' => true]);
    }

    private function chiedi(string $email = 'rosa@example.test'): ?string
    {
        $this->from(route('area-soci.login'))->post(route('area-soci.accesso-link'), ['email' => $email])
            ->assertRedirect(route('area-soci.login'))->assertSessionHas('status');
        $url = null;
        Mail::assertSent(LinkAccessoMail::class, function (LinkAccessoMail $mail) use (&$url): bool {
            $url = $mail->url;

            return true;
        });

        return $url;
    }

    public function test_il_socio_entra_una_volta_sola_e_l_anteprima_non_consuma_il_link(): void
    {
        $this->get(route('area-soci.login'))->assertOk()->assertSee('Oppure entra con un link via email');
        $primo = (string) $this->chiedi();
        $this->assertDatabaseMissing('link_accesso', ['token_hash' => basename($primo)]);

        $this->get($primo)->assertOk()->assertSee($this->socio->cognome, false);
        $this->get($primo)->assertOk();
        $this->assertGuest('socio');

        $this->post($primo)->assertRedirect(route('area-soci.dashboard'));
        $this->assertAuthenticatedAs($this->socio, 'socio');
        $this->assertDatabaseHas('accessi', ['guard' => 'socio', 'autenticabile_id' => $this->socio->id, 'esito' => 'login']);
        $this->get(route('area-soci.dashboard'))->assertOk();

        auth('socio')->logout();
        $this->post($primo)->assertRedirect(route('area-soci.login'))->assertSessionHasErrors('email');
        $this->assertGuest('socio');
        $this->get($primo)->assertStatus(410);
    }

    public function test_usarne_uno_annulla_gli_altri_e_il_cambio_password_annulla_tutto(): void
    {
        $primo = (string) $this->chiedi();
        Mail::fake();
        $this->travel(11)->minutes();
        $secondo = (string) $this->chiedi();
        $this->get($primo)->assertOk();
        $this->post($secondo)->assertRedirect(route('area-soci.dashboard'));
        auth('socio')->logout();
        $this->get($primo)->assertStatus(410);

        Mail::fake();
        $terzo = (string) $this->chiedi();
        $this->socio->refresh()->forceFill(['password_hash' => Hash::make('nuova-456')])->save();
        $this->post($terzo)->assertSessionHasErrors('email');
        $this->assertGuest('socio');
    }

    public function test_link_scaduto_o_spento_dopo_l_invio(): void
    {
        $url = (string) $this->chiedi();
        $this->travel(16)->minutes();
        $this->get($url)->assertStatus(410);
        $this->post($url)->assertSessionHasErrors('email');
        $this->travelBack();
        $this->get($url)->assertOk();

        AccessoSettings::per($this->associazione)->aggiorna(['link_email' => false]);
        $this->post($url)->assertSessionHasErrors('email');
        $this->assertGuest('socio');
        $this->get(route('area-soci.login'))->assertDontSee('Oppure entra con un link via email');
        $this->post(route('area-soci.accesso-link'), ['email' => 'rosa@example.test'])->assertNotFound();
    }

    public function test_stessa_risposta_e_nessuna_email_a_chi_non_puo_entrare(): void
    {
        $this->socioDi($this->associazione, ['email' => 'cessato@example.test', 'stato' => Socio::STATO_IN_ATTESA]);
        $revocato = $this->socioDi($this->associazione, ['email' => 'revocato@example.test']);
        $revocato->forceFill(['password_hash' => null])->save();
        $this->socioDi(Associazione::factory()->create(), ['email' => 'altrove@example.test']);

        foreach (['cessato@example.test', 'revocato@example.test', 'altrove@example.test', 'nessuno@example.test'] as $email) {
            $this->post(route('area-soci.accesso-link'), ['email' => $email])->assertSessionHas('status');
        }
        Mail::assertNothingSent();
        $this->assertSame(0, LinkAccesso::query()->withoutGlobalScopes()->count());
    }

    public function test_un_link_per_ogni_associazione_e_un_limite_per_persona(): void
    {
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->attiva($altra);
        $this->socioDi($altra);

        $this->withoutMiddleware(ThrottleRequests::class);
        for ($i = 0; $i < 6; $i++) {
            $this->post(route('area-soci.accesso-link'), ['email' => 'rosa@example.test'])->assertSessionHas('status');
        }
        Mail::assertSent(LinkAccessoMail::class, 2);

        // Dopo la pausa ne parte un altro mentre il primo vale ancora: chi
        // chiede a nome d'altri non lascia mai nessuno senza link
        $this->travel(11)->minutes();
        $this->post(route('area-soci.accesso-link'), ['email' => 'rosa@example.test']);
        Mail::assertSent(LinkAccessoMail::class, 4);
    }

    public function test_un_invio_fallito_non_blocca_il_tentativo_dopo(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::shouldReceive('mailer')->twice()->andThrow(new \RuntimeException('server di posta spento'));
        $this->post(route('area-soci.accesso-link'), ['email' => 'rosa@example.test'])->assertSessionHas('status');
        $this->post(route('area-soci.accesso-link'), ['email' => 'rosa@example.test'])->assertSessionHas('status');
    }

    public function test_parte_con_l_smtp_dell_associazione(): void
    {
        SmtpSetting::query()->create(['associazione_id' => $this->associazione->id, 'smtp_host' => '93.184.216.34', 'smtp_port' => 587, 'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls', 'from_email' => 'segreteria@example.test', 'from_name' => 'Segreteria']);
        $this->chiedi();
        Mail::assertSent(LinkAccessoMail::class, fn (LinkAccessoMail $mail) => $mail->from[0]['address'] === 'segreteria@example.test');
        $this->assertNotNull(config('mail.mailers.tenant-'.$this->associazione->id));
    }

    public function test_account_del_sito_solo_nella_sua_associazione_e_con_email_verificata(): void
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'piero@example.test', 'attivo' => true, 'email_verified_at' => now()]);
        Account::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'dubbio@example.test', 'attivo' => true, 'email_verified_at' => null]);
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->attiva($altra);

        $this->get(route('pubblico.login', $this->associazione->slug))->assertOk()->assertSee('Oppure entra con un link via email');
        $this->post(route('pubblico.accesso-link', $this->associazione->slug), ['email' => 'dubbio@example.test'])->assertSessionHas('status');
        $this->post(route('pubblico.accesso-link', $altra->slug), ['email' => 'piero@example.test'])->assertSessionHas('status');
        Mail::assertNothingSent();

        $this->post(route('pubblico.accesso-link', $this->associazione->slug), ['email' => 'piero@example.test'])->assertSessionHas('status');
        $url = '';
        Mail::assertSent(LinkAccessoMail::class, function (LinkAccessoMail $mail) use (&$url): bool {
            $url = $mail->url;

            return $mail->hasTo('piero@example.test');
        });
        $token = basename($url);
        $this->post(route('pubblico.accesso-link.entra', [$altra->slug, $token]))->assertSessionHasErrors('email');
        $this->post(route('area-soci.accesso-link.entra', $token))->assertSessionHasErrors('email');
        $this->assertGuest('account');
        $this->get($url)->assertOk();
        $this->post($url)->assertRedirect(route('pubblico.home.show', $this->associazione->slug));
        $this->assertAuthenticatedAs($account, 'account');
    }

    public function test_lo_attiva_solo_chi_gestisce_le_configurazioni(): void
    {
        AccessoSettings::per($this->associazione)->aggiorna(['link_email' => false]);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->get(route('configurazioni.index', ['section' => 'accesso']))->assertOk()->assertSee('link via email');
        $this->post(route('configurazioni.accesso'), ['link_email' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(AccessoSettings::per($this->associazione->fresh())->link_email);
    }

    public function test_l_email_si_compone_in_italiano_e_in_inglese(): void
    {
        $mail = new LinkAccessoMail($this->socio, 'https://example.test/x');
        $this->assertStringContainsString('15 minuti', $mail->render());
        app()->setLocale('en');
        $this->assertStringContainsString('15 minutes', (new LinkAccessoMail($this->socio, 'https://example.test/x'))->render());
    }
}
