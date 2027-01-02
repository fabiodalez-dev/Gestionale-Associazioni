<?php

namespace Tests\Feature\Accesso;

use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\SessioneStaff;
use App\Models\Utente;
use App\Notifications\Auth\DoppioFattoreAzzeratoNotification;
use App\Services\Accesso\AzzeraDoppioFattore;
use App\Services\Accesso\SessioniStaff;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CodiceDiVerificaFinto;
use Tests\TestCase;

/** Telefono e codici di recupero persi: un amministratore toglie il doppio fattore dal pannello (#515). */
class AzzeraDoppioFattoreTest extends TestCase
{
    use CodiceDiVerificaFinto, RefreshDatabase;

    private const CONFERMA = ['password' => 'password', 'codice' => '123456'];

    private Associazione $associazione;

    private Utente $admin;

    private Utente $operatore;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        Notification::fake();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->conDoppioFattore(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]));
        $this->admin->assignRole('admin_associazione');
        $this->operatore = $this->conDoppioFattore(Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]));
        $this->operatore->assignRole('operatore');
    }

    private function conDoppioFattore(Utente $utente): Utente
    {
        $this->conCodice($utente);
        $utente->forceFill(['two_factor_recovery_codes' => encrypt((string) json_encode(['codice-uno']))])->save();

        return $utente;
    }

    private function entraCome(Utente $utente): void
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_l_admin_lo_azzera_a_un_operatore_che_esce_ovunque_ed_e_avvisato(): void
    {
        $scadenza = now()->subDays(30)->startOfSecond();
        $this->operatore->forceFill(['obbligo_2fa_dal' => $scadenza, 'remember_token' => 'vecchio'])->save();
        $this->operatore->createToken('app');
        SessioneStaff::query()->forceCreate(['utente_id' => $this->operatore->id, 'dispositivo' => hash('sha256', 'a'), 'descrizione' => 'Firefox', 'ultimo_uso_at' => now()]);
        DB::table('sessions')->insert(['id' => 'aperta', 'user_id' => $this->operatore->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        $calendario = route('calendario-personale.feed', ['token' => CalendarioFeedToken::genera($this->operatore, $this->associazione->id)]);
        $this->entraCome($this->admin);

        $this->get(route('ruoli.index'))->assertSee(route('doppio-fattore.conferma', $this->operatore), false);
        $this->get(route('doppio-fattore.conferma', $this->operatore))->assertOk()
            ->assertSee($this->operatore->email)->assertSee('di persona o con una telefonata')->assertSee('name="codice"', false);
        $this->delete(route('doppio-fattore.azzera', $this->operatore), self::CONFERMA)->assertRedirect(route('ruoli.index'))->assertSessionHas('success');

        $dopo = $this->operatore->fresh();
        $this->assertNull($dopo->two_factor_secret);
        $this->assertNull($dopo->two_factor_recovery_codes);
        $this->assertNull($dopo->two_factor_confirmed_at);
        $this->assertNotSame('vecchio', $dopo->remember_token);
        $this->assertSame(0, $dopo->tokens()->count());
        $this->assertSame(0, SessioneStaff::query()->di($dopo)->aperte()->count());
        $this->assertFalse(DB::table('sessions')->where('id', 'aperta')->exists());
        $this->assertNull(CalendarioFeedToken::attivoDi($dopo, $this->associazione->id));
        $this->get($calendario)->assertNotFound();
        // L'obbligo non riparte da capo
        $this->assertTrue($scadenza->equalTo($dopo->obbligo_2fa_dal));
        $this->assertNotNull($this->admin->fresh()->two_factor_confirmed_at);

        Notification::assertSentTo($this->operatore, DoppioFattoreAzzeratoNotification::class, fn (DoppioFattoreAzzeratoNotification $n): bool => $n->chi === $this->admin->nome_completo);
        $riga = Activity::query()->where('description', 'Azzerato il doppio fattore')->sole();
        $this->assertTrue($riga->causer->is($this->admin));
        $this->assertTrue($riga->subject->is($this->operatore));
        $this->assertSame('sicurezza', $riga->log_name);
    }

    public function test_senza_password_e_codice_giusti_non_cambia_niente(): void
    {
        $this->entraCome($this->admin);
        foreach ([[], ['password' => 'password'], ['password' => 'sbagliata', 'codice' => '123456'], ['password' => 'password', 'codice' => '000000']] as $dati) {
            $this->delete(route('doppio-fattore.azzera', $this->operatore), $dati)->assertSessionHasErrors();
        }

        $this->assertTrue($this->operatore->fresh()->hasEnabledTwoFactorAuthentication());
        Notification::assertNothingSent();
    }

    public function test_chi_non_ha_il_doppio_fattore_deve_prima_attivarlo(): void
    {
        $this->admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->entraCome($this->admin);

        $this->get(route('doppio-fattore.conferma', $this->operatore))->assertOk()->assertSee('attivala dal tuo profilo')->assertDontSee('name="codice"', false);
        $this->delete(route('doppio-fattore.azzera', $this->operatore), ['password' => 'password'])->assertSessionHasErrors('codice');
        $this->assertTrue($this->operatore->fresh()->hasEnabledTwoFactorAuthentication());
    }

    /** @return array<string, array{string}> */
    public static function fuoriPortata(): array
    {
        return array_combine($chi = ['se stesso', 'altro admin', 'altra associazione', 'senza associazione', 'super admin'], array_map(fn (string $c): array => [$c], $chi));
    }

    #[DataProvider('fuoriPortata')]
    public function test_l_admin_non_puo_con_gli_altri(string $chi): void
    {
        $persona = match ($chi) {
            'se stesso' => $this->admin,
            'altro admin' => $this->conDoppioFattore(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id])),
            'altra associazione' => $this->conDoppioFattore(Utente::factory()->operatore()->create(['associazione_id' => Associazione::factory()->create()->id])),
            'senza associazione' => $this->conDoppioFattore(Utente::factory()->operatore()->create(['associazione_id' => null])),
            default => $this->conDoppioFattore(Utente::factory()->superAdmin()->create()),
        };
        $this->entraCome($this->admin);

        $this->get(route('ruoli.index'))->assertOk()->assertDontSee(route('doppio-fattore.conferma', $persona), false);
        $this->get(route('doppio-fattore.conferma', $persona))->assertForbidden();
        $this->delete(route('doppio-fattore.azzera', $persona), self::CONFERMA)->assertForbidden();
        $this->assertTrue($persona->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_un_operatore_non_puo_nemmeno_con_un_collega(): void
    {
        $collega = $this->conDoppioFattore(Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]));
        $this->entraCome($this->operatore);

        $this->get(route('doppio-fattore.conferma', $collega))->assertForbidden();
        $this->delete(route('doppio-fattore.azzera', $collega), self::CONFERMA)->assertForbidden();
        $this->assertTrue($collega->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_il_super_admin_puo_con_tutti_tranne_che_con_se_stesso(): void
    {
        $super = $this->conDoppioFattore(Utente::factory()->superAdmin()->create());
        $altro = $this->conDoppioFattore(Utente::factory()->superAdmin()->create());
        $this->actingAs($super);

        $pagina = $this->get(route('amministratori.index'))->assertOk();
        foreach ([$altro, $this->admin, $this->operatore] as $persona) {
            $pagina->assertSee(route('doppio-fattore.conferma', $persona), false);
            $this->delete(route('doppio-fattore.azzera', $persona), self::CONFERMA)->assertRedirect(route('amministratori.index'))->assertSessionHas('success');
            $this->assertFalse($persona->fresh()->hasEnabledTwoFactorAuthentication());
        }
        $pagina->assertDontSee(route('doppio-fattore.conferma', $super), false);
        $this->delete(route('doppio-fattore.azzera', $super), self::CONFERMA)->assertForbidden();
        $this->assertTrue($super->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_chi_non_l_ha_attivo_non_si_propone(): void
    {
        $senza = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->entraCome($this->admin);

        $this->get(route('ruoli.index'))->assertDontSee(route('doppio-fattore.conferma', $senza), false);
        $this->get(route('doppio-fattore.conferma', $senza))->assertRedirect(route('ruoli.index'))->assertSessionHas('error');
        $this->delete(route('doppio-fattore.azzera', $senza), self::CONFERMA)->assertRedirect(route('ruoli.index'))->assertSessionHas('error');
        Notification::assertNothingSent();
    }

    public function test_dopo_si_entra_con_la_sola_password(): void
    {
        app(AzzeraDoppioFattore::class)->esegui($this->operatore, $this->admin);

        $this->post('/login', ['email' => $this->operatore->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($this->operatore->fresh(), 'web');
    }

    public function test_il_super_admin_che_conferma_senza_codice_vede_il_modulo(): void
    {
        config(['sicurezza.super_admin_2fa_obbligatoria' => false]);
        $this->entraCome(Utente::factory()->superAdmin()->create());

        $this->get(route('doppio-fattore.conferma', $this->operatore))->assertOk()
            ->assertSee('name="password"', false)->assertDontSee('name="codice"', false)->assertDontSee('attivala dal tuo profilo');
    }

    public function test_chi_era_gia_sulla_pagina_del_codice_torna_al_login(): void
    {
        foreach ([['get', []], ['post', ['code' => '123456']], ['post', ['recovery_code' => 'codice-uno']]] as [$metodo, $dati]) {
            $this->conDoppioFattore($this->operatore);
            $this->post('/login', ['email' => $this->operatore->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
            app(AzzeraDoppioFattore::class)->esegui($this->operatore, $this->admin);

            $this->{$metodo}(route('two-factor.login'), $dati)->assertRedirect(route('login'))->assertSessionHas('status')->assertSessionMissing('login.id');
            $this->assertGuest('web');
        }
    }

    public function test_la_pagina_del_codice_dice_a_chi_chiedere(): void
    {
        $this->post('/login', ['email' => $this->operatore->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
        $this->get(route('two-factor.login'))->assertOk()->assertSee('Chiedi a un amministratore del gestionale di azzerare il doppio fattore, o a chi gestisce il server se sei super admin');
    }

    public function test_da_riga_di_comando_chiude_gli_accessi_e_avvisa(): void
    {
        $this->operatore->createToken('app');

        $this->artisan('admin:recupera-accesso', ['email' => $this->operatore->email, '--azzera-2fa' => true])->expectsOutputToContain('fuori da tutti i dispositivi')->assertSuccessful();

        $this->assertFalse($this->operatore->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame(0, $this->operatore->tokens()->count());
        Notification::assertSentTo($this->operatore, DoppioFattoreAzzeratoNotification::class, fn (DoppioFattoreAzzeratoNotification $n): bool => $n->chi === null
            && str_contains(implode(' ', $n->toMail($this->operatore)->introLines), 'chi gestisce il server ha azzerato'));
        $this->assertNull(Activity::query()->where('description', 'Azzerato il doppio fattore da riga di comando')->sole()->causer_id);
    }

    public function test_senza_posta_il_doppio_fattore_e_comunque_azzerato(): void
    {
        Notification::shouldReceive('send')->andThrow(new RuntimeException('Posta spenta'));

        app(AzzeraDoppioFattore::class)->esegui($this->operatore, $this->admin);

        $this->assertFalse($this->operatore->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_se_un_passo_non_riesce_non_resta_a_meta(): void
    {
        $this->mock(SessioniStaff::class)->shouldReceive('chiudiDopoRevoca')->andThrow(new RuntimeException('Base di dati spenta'));

        $this->assertThrows(fn () => app(AzzeraDoppioFattore::class)->esegui($this->operatore, $this->admin), RuntimeException::class);

        $this->assertTrue($this->operatore->fresh()->hasEnabledTwoFactorAuthentication());
        Notification::assertNothingSent();
    }
}
