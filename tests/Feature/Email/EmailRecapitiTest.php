<?php

namespace Tests\Feature\Email;

use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Notifications\VolontariTurni\PromemoriaTurnoNotification;
use App\Services\Email\EmailService;
use App\Services\Email\MancatiRecapiti;
use App\Services\Email\RecipientSelector;
use App\Services\Email\TenantMailer;
use App\Support\OraItaliana;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification as Notifiche;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Indirizzi che non funzionano: riconoscimento, esclusione dagli invii, ripristino. */
class EmailRecapitiTest extends EmailTestCase
{
    private const RITORNO = "From: MAILER-DAEMON@mx.example.net\r\nSubject: Undelivered Mail\r\n\r\nReporting-MTA: dns; mx.example.net\r\n\r\n"
        ."Final-Recipient: rfc822; anna@example.com\r\nOriginal-Recipient: rfc822;anna@example.com\r\nAction: failed\r\nStatus: 5.1.1\r\nDiagnostic-Code: smtp; 550 5.1.1\r\n    User unknown\r\n  \r\n"
        ."Final-Recipient: rfc822; bruno@example.com\r\nAction: failed\r\nStatus: 5.0.0\r\nDiagnostic-Code: smtp; 552 5.2.2 Mailbox full\r\n\r\n"
        ."Final-Recipient: rfc822; carla@example.com\r\nAction: delayed\r\nStatus: 4.4.1\r\n";

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(string $email, ?Associazione $associazione = null): Socio
    {
        return Socio::factory()->create(['associazione_id' => ($associazione ?? $this->associazione)->id, 'email' => $email, 'stato' => 'Attivo']);
    }

    /** @return array<string, array{string, bool|null}> */
    public static function errori(): array
    {
        return [
            'inesistente' => ['Expected response code "250" but got code "550", with message "550 5.1.1 User unknown".', true],
            'senza codice esteso' => ['550 No such user here', true],
            'casella piena' => ['452 4.2.2 The email account is over quota', false],
            'casella Hotmail inesistente' => ['550 5.5.0 Requested action not taken: mailbox unavailable (S2017062302).', true],
            'destinatario Microsoft 365 inesistente' => ['550 5.4.1 Recipient address rejected: Access denied. AS(201806281)', true],
            'server che non risponde' => ['5.4.1', false],
            'rifiuto senza codice chiaro' => ['550 Requested action not taken: mailbox unavailable', null],
            'limite di invio Amazon' => ['454 Throttling failure: Daily message quota exceeded.', null],
            'limite di invio Google' => ['550 5.4.5 Daily user sending quota exceeded.', null],
            'antispam' => ['550 5.7.1 Message rejected as spam', null],
            'antispam che cita l\'utente' => ['550 5.7.1 user unknown', null],
            'mittente rifiutato' => ['553 5.1.8 Sender address rejected: Domain not found', null],
            'credenziali' => ['535 5.7.8 Authentication failed', null],
            'un indirizzo IP' => ['Connection could not be established with 5.1.1.7', null],
        ];
    }

    #[DataProvider('errori')]
    public function test_conta_solo_quello_che_dipende_dall_indirizzo(string $errore, ?bool $permanente): void
    {
        $this->assertSame($permanente, app(MancatiRecapiti::class)->classifica($errore)['permanente'] ?? null);
    }

    public function test_un_indirizzo_inesistente_non_si_riprova_ed_esce_dagli_invii(): void
    {
        $this->configuraSmtp();
        $anna = $this->socio('anna@example.com');
        // Non un nome: l'email inventata dell'amministratore, in alto nella pagina, può contenerlo
        $this->socio('chi-riceve@example.com');
        $item = app(EmailService::class)->queueEmail($this->associazione->id, 'anna@example.com', 'Anna', 'Avviso', '<p>x</p>', $anna->id);
        $this->mock(TenantMailer::class, fn ($mock) => $mock->shouldReceive('send')->once()->andReturn(['success' => false, 'error' => '550 5.1.1 <anna@example.com>: User unknown']));
        app(EmailService::class)->processQueue($this->associazione);

        $this->assertSame(EmailQueue::STATUS_FAILED, $item->refresh()->status);
        $this->assertTrue($anna->refresh()->emailNonFunziona());
        $this->assertSame(['chi-riceve@example.com'], app(RecipientSelector::class)->recipients($this->associazione->id, 'all')->pluck('email')->all());
        $this->actingAs($this->admin)->get(route('soci.show', $anna))->assertOk()->assertSee('Non funziona');
        $this->get(route('email-recapiti.index'))->assertOk()->assertSee('anna@example.com')->assertDontSee('chi-riceve@example.com');

        // Con l'indirizzo corretto si riparte da zero
        $anna->update(['email' => 'anna.nuova@example.com']);
        $this->assertSame(0, $anna->refresh()->email_errori);
        $this->assertNull($anna->email_errore);
        $this->assertSame(2, app(RecipientSelector::class)->count($this->associazione->id, 'all'));
    }

    public function test_la_casella_piena_conta_dopo_tre_giorni_diversi(): void
    {
        $anna = $this->socio('anna@example.com');
        $recapiti = app(MancatiRecapiti::class);
        foreach (['2027-01-10 09:00' => 1, '2027-01-10 15:00' => 1, '2027-01-12 09:00' => 2, '2027-06-12 09:00' => 1, '2027-06-13 09:00' => 2, '2027-06-14 09:00' => 3, '2027-06-15 09:00' => 3] as $quando => $attesi) {
            Carbon::setTestNow($quando);
            $this->assertFalse($recapiti->daInvio($anna, 'anna@example.com', '452 4.2.2 Mailbox full'));
            $this->assertSame($attesi, $anna->refresh()->email_errori, $quando);
        }
        $this->assertTrue($anna->emailNonFunziona());
    }

    public function test_conta_anche_l_errore_di_una_notifica_ma_non_quello_di_un_altro_destinatario(): void
    {
        $anna = $this->socio('anna@example.com');
        $avviso = new class extends Notification {};
        event(new NotificationFailed($anna, $avviso, 'mail', ['exception' => new RuntimeException('550 5.1.1 <copia@example.com>: User unknown')]));
        $this->assertSame(0, $anna->refresh()->email_errori);
        event(new NotificationFailed($anna, $avviso, 'mail', ['exception' => new RuntimeException('550 5.1.1 <Anna@example.com>: User unknown')]));
        $this->assertTrue($anna->refresh()->emailNonFunziona());
    }

    public function test_il_messaggio_di_ritorno_segna_solo_i_destinatari_falliti(): void
    {
        [$anna, $bruno, $carla] = array_map(fn (string $n) => $this->socio($n.'@example.com'), ['anna', 'bruno', 'carla']);
        $altra = Associazione::factory()->create();
        $omonima = $this->socio('anna@example.com', $altra);

        $this->actingAs($this->admin)->post(route('email-recapiti.store'), ['file' => UploadedFile::fake()->createWithContent('ritorno.eml', self::RITORNO)])
            ->assertSessionHasNoErrors()->assertRedirect(route('email-recapiti.index'));
        $this->assertTrue($anna->refresh()->emailNonFunziona());
        $this->assertSame(1, $bruno->refresh()->email_errori);
        $this->assertSame('Casella piena', $bruno->email_errore);
        $this->assertSame(0, $carla->refresh()->email_errori);
        $this->assertSame(0, Socio::withoutGlobalScopes()->find($omonima->id)->email_errori);

        $this->delete(route('email-recapiti.destroy', $anna))->assertSessionHas('success');
        $this->assertSame(0, $anna->refresh()->email_errori);
        $this->delete(route('email-recapiti.destroy', $omonima))->assertNotFound();
    }

    public function test_nel_messaggio_di_ritorno_il_testo_vince_sul_codice_generico(): void
    {
        $blocco = "Final-Recipient: rfc822; anna@example.com\nAction: failed\nStatus: 5.4.1\nDiagnostic-Code: smtp;550 5.4.1 Recipient address rejected: Access denied\n";
        $this->assertTrue(app(MancatiRecapiti::class)->leggi($blocco)['anna@example.com']['permanente']);
        $this->assertFalse(app(MancatiRecapiti::class)->leggi(str_replace('Recipient address rejected: Access denied', 'Connection timed out', $blocco))['anna@example.com']['permanente']);
    }

    public function test_il_promemoria_del_turno_non_parte_verso_un_indirizzo_che_non_funziona(): void
    {
        Notifiche::fake();
        [$anna, $bruno] = [$this->socio('anna@example.com'), $this->socio('bruno@example.com')];
        $anna->forceFill(['email_errori' => Socio::EMAIL_ERRORI_MASSIMI])->saveQuietly();
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno()->addDay(), 'stato' => Turno::STATO_APERTO]);
        foreach ([$anna, $bruno] as $socio) {
            TurnoAssegnazione::query()->create(['associazione_id' => $this->associazione->id, 'turno_id' => $turno->id, 'socio_id' => $socio->id, 'stato' => TurnoAssegnazione::STATO_CONFERMATO]);
        }
        $this->artisan('turni:promemoria')->assertSuccessful();
        Notifiche::assertNothingSentTo($anna);
        Notifiche::assertSentTo($bruno, PromemoriaTurnoNotification::class);
    }

    public function test_a_mano_si_segna_un_indirizzo_e_gli_errori_estranei_sono_spiegati(): void
    {
        $anna = $this->socio('anna@example.com');
        $this->actingAs($this->admin);
        $url = route('email-recapiti.store');
        $this->post($url, ['messaggio' => 'Non è arrivata'])->assertSessionHasErrors('messaggio');
        $this->post($url, ['indirizzo' => 'anna@example.com', 'messaggio' => '550 5.7.1 blocked'])->assertSessionHasErrors('messaggio');
        $this->post($url, ['indirizzo' => 'nessuno@example.com'])->assertSessionHasErrors('indirizzo');
        $this->assertSame(0, $anna->refresh()->email_errori);
        $this->post($url, ['indirizzo' => 'ANNA@example.com'])->assertSessionHasNoErrors();
        $this->assertSame('Segnato a mano', $anna->refresh()->email_errore);
    }

    public function test_chi_vede_una_sede_sola_non_tocca_gli_altri(): void
    {
        $anna = $this->socio('altra-sede@example.com');
        $sede = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $limitato = $this->creaAdminPer($this->associazione);
        // L'amministratore vede sempre tutte le sedi
        $limitato->forceFill(['ruolo' => Utente::RUOLO_OPERATORE, 'limitato_sedi' => true])->save();
        $limitato->sedi()->attach($sede->id);
        app(MancatiRecapiti::class)->segna($anna, 'Casella piena', false);

        $this->actingAs($limitato)->get(route('email-recapiti.index'))->assertOk()->assertDontSee('altra-sede@example.com');
        $this->post(route('email-recapiti.store'), ['indirizzo' => 'altra-sede@example.com'])->assertSessionHasErrors('indirizzo');
        $this->delete(route('email-recapiti.destroy', $anna))->assertNotFound();
    }
}
