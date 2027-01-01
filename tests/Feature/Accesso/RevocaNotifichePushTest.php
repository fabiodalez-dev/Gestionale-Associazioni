<?php

namespace Tests\Feature\Accesso;

use App\Jobs\InviaNotificaPush;
use App\Mail\PasskeyAggiuntaMail;
use App\Models\Associazione;
use App\Models\FirmaDocumento;
use App\Models\IscrizionePush;
use App\Models\RichiestaFirma;
use App\Models\Socio;
use App\Notifications\Moduli\DocumentoDaFirmareNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Comunicazione\NotifichePush;
use App\Services\Email\TenantNotificationMailer;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/** I telefoni di chi cambia la password o non entra più nell'area soci smettono di ricevere avvisi (#510). */
class RevocaNotifichePushTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
    }

    private function socio(): Socio
    {
        return Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'email' => 'ada-'.uniqid().'@example.com']);
    }

    private function telefono(Socio $socio): IscrizionePush
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.uniqid('', true);

        return IscrizionePush::create(['associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'impronta' => hash('sha256', $endpoint), 'endpoint' => $endpoint, 'p256dh' => 'B', 'auth' => 'a']);
    }

    private function telefoni(Socio $socio): int
    {
        return IscrizionePush::allTenants()->where('socio_id', $socio->id)->count();
    }

    public function test_cambiare_la_password_toglie_tutti_i_telefoni_solo_di_quel_socio(): void
    {
        [$socio, $altro] = [$this->socio(), $this->socio()];
        $this->telefono($socio);
        $this->telefono($socio);
        $this->telefono($altro);

        $socio->update(['telefono' => '333 1234567']);
        $this->assertSame(2, $this->telefoni($socio), 'Un\'altra modifica non c\'entra');

        // «Password dimenticata», dalla pagina vera
        $token = bin2hex(random_bytes(32));
        $socio->forceFill(['password_reset_token' => Socio::hashTokenReset($token), 'password_reset_expires' => now()->addHour()])->save();
        $this->post(route('area-soci.set-password.store', ['token' => $token]), ['password' => 'Nuova-chiave-88!', 'password_confirmation' => 'Nuova-chiave-88!'])->assertRedirect(route('area-soci.login'));
        $this->assertSame([0, 1], [$this->telefoni($socio), $this->telefoni($altro)]);
    }

    public function test_chi_cessa_perde_i_telefoni_e_chi_e_sospeso_li_tiene(): void
    {
        $socio = $this->socio();
        $this->telefono($socio);
        $socio->update(['stato' => Socio::STATO_SOSPESO]);
        $this->assertSame(1, $this->telefoni($socio), 'Un sospeso entra ancora nell\'area soci');
        $socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->assertSame(0, $this->telefoni($socio));
    }

    public function test_dal_cestino_la_scheda_torna_senza_i_vecchi_telefoni(): void
    {
        $socio = $this->socio();
        $this->telefono($socio);
        $socio->delete();
        $this->assertSame(0, $this->telefoni($socio));
        $socio->restore();
        $this->assertSame(0, $this->telefoni($socio));

        // Eliminazione definitiva
        $this->telefono($socio);
        $socio->forceDelete();
        $this->assertSame(0, $this->telefoni($socio));
    }

    public function test_unendo_due_schede_il_telefono_passa_a_quella_che_resta(): void
    {
        [$principale, $doppia] = [$this->socio(), $this->socio()];
        $this->telefono($doppia);
        app(MergeSociService::class)->merge($principale, $doppia);
        $this->assertSame([1, 0], [$this->telefoni($principale), $this->telefoni($doppia)]);
    }

    public function test_non_si_accoda_niente_a_chi_non_puo_entrare(): void
    {
        Bus::fake([InviaNotificaPush::class]);
        $socio = $this->socio();
        $this->telefono($socio);
        app(NotifichePush::class)->accoda($socio, 'Prova');
        Bus::assertDispatchedTimes(InviaNotificaPush::class, 1);

        // Stato cambiato senza passare dal modello: la riga è rimasta
        Socio::query()->withoutGlobalScopes()->whereKey($socio->id)->update(['stato' => Socio::STATO_RADIATO]);
        $this->assertSame(1, $this->telefoni($socio));
        app(NotifichePush::class)->accoda($socio->fresh(), 'Prova');
        Bus::assertDispatchedTimes(InviaNotificaPush::class, 1);
    }

    public function test_le_email_di_sicurezza_non_arrivano_sul_telefono(): void
    {
        Bus::fake([InviaNotificaPush::class]);
        $socio = $this->socio();
        $this->telefono($socio);

        $this->post(route('area-soci.password.email'), ['email' => $socio->email])->assertSessionHasNoErrors();
        TenantNotificationMailer::avvisa($socio, new PasskeyAggiuntaMail($socio, 'Telefono'));
        Bus::assertNotDispatched(InviaNotificaPush::class);

        // Un avviso normale invece sì: la prova qui sopra non passa a vuoto
        $richiesta = RichiestaFirma::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Statuto', 'impronta' => str_repeat('0', 64), 'scade_il' => OraItaliana::giorno()->addDays(3)]);
        $firma = FirmaDocumento::create(['associazione_id' => $this->associazione->id, 'richiesta_id' => $richiesta->id, 'socio_id' => $socio->id]);
        $socio->notify(new DocumentoDaFirmareNotification($firma));
        Bus::assertDispatchedTimes(InviaNotificaPush::class, 1);
    }

    public function test_il_profilo_dice_che_la_password_disattiva_gli_avvisi_e_da_chi_passano(): void
    {
        $this->actingAs($this->socio(), 'socio')->get(route('area-soci.profilo'))->assertOk()
            ->assertSee('Se cambi la password gli avvisi si disattivano su tutti i dispositivi')
            ->assertSee('Gli avvisi passano dal servizio del tuo browser o telefono (Google, Apple, Mozilla o Microsoft). Titolo e testo viaggiano cifrati');
    }
}
