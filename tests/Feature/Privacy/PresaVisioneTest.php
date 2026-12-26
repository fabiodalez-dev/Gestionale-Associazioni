<?php

namespace Tests\Feature\Privacy;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\Lettera;
use App\Models\PresaVisione;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\VersioneTesto;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Email\EmailService;
use App\Services\Email\TenantMailer;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Services\Privacy\PreseVisione;
use App\Settings\ModuliSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Tests\TestCase;

/** Versioni dei testi dell'associazione, presa visione, avvisi e registro. */
class PresaVisioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->admin = $this->admin($this->associazione->id);
        $this->socio = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri', 'email' => 'anna@example.com']);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function socio(array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    private function admin(string $associazioneId): Utente
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazioneId]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);

        return $admin;
    }

    private function come(Utente|Socio|Account $chi): static
    {
        $this->esci();
        $guardia = match (true) {
            $chi instanceof Utente => 'web',
            $chi instanceof Socio => 'socio',
            default => 'account',
        };

        // Come in una richiesta vera: niente impostazioni lette prima
        $chi->unsetRelations();

        return $this->actingAs($chi, $guardia)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    private function esci(): void
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->flushSession();
    }

    /** @param  array<string, mixed>  $opzioni */
    private function pubblica(string $tipo = 'regolamento', string $titolo = 'Regolamento interno', array $opzioni = ['chiedi_presa_visione' => '1']): VersioneTesto
    {
        $this->come($this->admin)->post(route('privacy-registri.testi.store'), ['tipo' => $tipo])->assertRedirect();
        $bozza = VersioneTesto::allTenants()->where('associazione_id', $this->associazione->id)->where('tipo', $tipo)->whereNull('pubblicata_at')->sole();
        $this->put(route('privacy-registri.testi.update', $bozza), ['titolo' => $titolo, 'testo' => '<p>Regole di <strong>'.$titolo.'</strong></p><script>alert(1)</script>', 'novita' => 'Orari nuovi'])->assertSessionHasNoErrors();
        $this->post(route('privacy-registri.testi.pubblica', $bozza), $opzioni)->assertSessionHas('success');

        return $bozza->fresh();
    }

    private function smtp(int $allOra = 100): void
    {
        SmtpSetting::create([
            'associazione_id' => $this->associazione->id, 'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_user' => 'utente',
            'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls', 'from_email' => 'noreply@example.com', 'from_name' => 'Prova', 'max_per_hour' => $allOra,
        ]);
    }

    /** @return array{0: Socio, 1: Account, 2: Tutela, 3: string} */
    private function minorenne(array $altro = []): array
    {
        $figlio = $this->socio($altro + ['nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2012-05-05', 'email' => 'leo@example.com']);
        $tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ugo', 'cognome' => 'Blu', 'email' => 'ugo@example.com']);
        $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);

        return [$figlio, $tutore, $tutela, "/a/{$this->associazione->slug}/account/tutele/{$tutela->id}"];
    }

    private function link(EmailQueue $email): string
    {
        $this->assertSame(1, preg_match('#href="([^"]*condivisi/testi[^"]*)"#', $email->body_html, $m));

        return html_entity_decode($m[1]);
    }

    public function test_avviso_non_bloccante_conferma_una_volta_sola_e_versione_nuova(): void
    {
        $this->come($this->socio)->get(route('area-soci.dashboard'))->assertOk()->assertDontSee('qualcosa da leggere');
        $versione = $this->pubblica();
        $this->assertSame(1, $versione->numero);
        $this->assertStringNotContainsString('<script', (string) $versione->testo);
        $this->assertSame('2026-11-10', $versione->valida_dal->toDateString());

        // L'avviso c'è, ma le altre pagine si aprono come prima
        $this->come($this->socio)->get(route('area-soci.dashboard'))->assertOk()->assertSee('qualcosa da leggere');
        $this->get(route('area-soci.quote'))->assertOk();
        $this->get(route('area-soci.documenti'))->assertSee('Regolamento interno')->assertSee('Da leggere');
        $this->get(route('area-soci.testi.show', $versione))->assertOk()->assertSee('Orari nuovi')->assertSee('non è un consenso')->assertSee('Ho letto il testo');
        $this->post(route('area-soci.testi.conferma', $versione))->assertRedirect(route('area-soci.documenti'))->assertSessionHas('success');
        Carbon::setTestNow('2026-11-11 10:00:00');
        $this->post(route('area-soci.testi.conferma', $versione));
        $presa = PresaVisione::allTenants()->sole();
        $this->assertSame(['area_soci', 'Anna Neri', '2026-11-10'], [$presa->modo, $presa->confermata_da, $presa->confermata_at->toDateString()]);
        $this->assertSame(0, Consenso::allTenants()->count());
        $this->get(route('area-soci.dashboard'))->assertDontSee('qualcosa da leggere');

        // Una versione nuova si chiede di nuovo e la vecchia non si apre più
        $nuova = $this->pubblica(titolo: 'Regolamento rivisto');
        $this->assertSame(2, $nuova->numero);
        $this->come($this->socio)->get(route('area-soci.dashboard'))->assertSee('qualcosa da leggere');
        $this->get(route('area-soci.testi.show', $versione))->assertNotFound();
    }

    public function test_una_versione_pubblicata_non_si_modifica(): void
    {
        $versione = $this->pubblica();
        $this->put(route('privacy-registri.testi.update', $versione), ['titolo' => 'Altro', 'testo' => '<p>Altro</p>'])->assertSessionHasErrors('testo');
        $this->post(route('privacy-registri.testi.pubblica', $versione))->assertSessionHasErrors('testo');
        $this->delete(route('privacy-registri.testi.destroy', $versione))->assertSessionHasErrors('testo');
        $this->assertSame('Regolamento interno', $versione->fresh()->titolo);

        $this->expectException(LogicException::class);
        $versione->fresh()->update(['testo' => '<p>Cambiato</p>']);
    }

    public function test_bozza_nascosta_e_informativa_del_sito_solo_se_scelto(): void
    {
        $this->associazione->update(['privacy_policy_html' => '<p>Informativa di oggi</p>']);
        $this->come($this->admin)->post(route('privacy-registri.testi.store'), ['tipo' => 'informativa']);
        $this->post(route('privacy-registri.testi.store'), ['tipo' => 'informativa']);
        $bozza = VersioneTesto::allTenants()->sole();
        $this->assertStringContainsString('Informativa di oggi', (string) $bozza->testo);
        $this->get(route('privacy-registri.testi.show', $bozza))->assertOk()->assertSee('Usa questo testo anche');
        $this->come($this->socio)->get(route('area-soci.documenti'))->assertDontSee('Informativa sulla privacy');
        $this->get(route('area-soci.testi.show', $bozza))->assertNotFound();

        $this->pubblica('informativa', 'Prima', []);
        $this->assertSame('<p>Informativa di oggi</p>', $this->associazione->fresh()->privacy_policy_html);
        $this->pubblica('informativa', 'Seconda', ['sul_sito' => '1']);
        $this->assertStringContainsString('Seconda', (string) $this->associazione->fresh()->privacy_policy_html);
        // Senza la richiesta di presa visione si legge e basta
        $this->come($this->socio)->get(route('area-soci.dashboard'))->assertDontSee('qualcosa da leggere');
        $this->post(route('area-soci.testi.conferma', VersioneTesto::allTenants()->where('numero', 2)->sole()))->assertForbidden();

        $this->come($this->admin)->post(route('privacy-registri.testi.store'), ['tipo' => 'codice_condotta']);
        $vuota = VersioneTesto::allTenants()->where('tipo', 'codice_condotta')->sole();
        $this->post(route('privacy-registri.testi.pubblica', $vuota))->assertSessionHasErrors('testo');
    }

    public function test_l_informativa_del_sito_la_cambia_solo_chi_gestisce_le_configurazioni(): void
    {
        $this->associazione->update(['privacy_policy_html' => '<p>Informativa di oggi</p>']);
        $presidente = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'presidente']);
        $presidente->assignRole('presidente');
        $this->come($presidente)->post(route('privacy-registri.testi.store'), ['tipo' => 'informativa'])->assertRedirect();
        $bozza = VersioneTesto::allTenants()->sole();
        $this->get(route('privacy-registri.testi.show', $bozza))->assertOk()->assertSee('Salva bozza')->assertDontSee('name="sul_sito"', false);
        $this->post(route('privacy-registri.testi.pubblica', $bozza), ['sul_sito' => '1'])->assertForbidden();
        $this->assertNull($bozza->fresh()->pubblicata_at);
        $this->post(route('privacy-registri.testi.pubblica', $bozza))->assertSessionHas('success');
        $this->assertSame('<p>Informativa di oggi</p>', $this->associazione->fresh()->privacy_policy_html);
    }

    public function test_una_correzione_al_sito_non_si_perde_senza_saperlo(): void
    {
        $this->pubblica('informativa', 'Prima', ['sul_sito' => '1']);
        $this->post(route('privacy-registri.testi.store'), ['tipo' => 'informativa']);
        $bozza = VersioneTesto::allTenants()->whereNull('pubblicata_at')->sole();
        $spunta = fn (): bool => preg_match('/id="sul_sito"[^>]*checked/', (string) $this->get(route('privacy-registri.testi.show', $bozza))->assertOk()->getContent()) === 1;
        $this->assertTrue($spunta());

        // Corretta da Configurazioni: la spunta non è più già messa e la pagina lo dice
        $this->associazione->fresh()->update(['privacy_policy_html' => '<p>Corretta a mano</p>']);
        $this->assertFalse($spunta());
        $this->get(route('privacy-registri.testi.show', $bozza))->assertSee('è stata cambiata');
    }

    public function test_finche_la_nuova_non_e_in_vigore_si_legge_anche_quella_che_vale(): void
    {
        $prima = $this->pubblica();
        $this->post(route('privacy-registri.testi.store'), ['tipo' => 'regolamento']);
        $nuova = VersioneTesto::allTenants()->whereNull('pubblicata_at')->sole();
        $this->put(route('privacy-registri.testi.update', $nuova), ['titolo' => 'Regolamento nuovo', 'testo' => '<p>Nuovo</p>', 'valida_dal' => '2027-01-10'])->assertSessionHasNoErrors();
        $this->post(route('privacy-registri.testi.pubblica', $nuova), ['chiedi_presa_visione' => '1'])->assertSessionHas('success');
        $this->get(route('privacy-registri.testi.show', $prima))->assertSee('ancora in vigore');

        $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Regolamento interno')->assertSee('Regolamento nuovo')->assertSee('in vigore dal 10/01/2027');
        $this->get(route('area-soci.testi.show', $prima))->assertOk();
        // In Italia è già il 10 gennaio
        Carbon::setTestNow('2027-01-09 23:30:00');
        $this->get(route('area-soci.testi.show', $prima))->assertNotFound();
        $this->get(route('area-soci.testi.show', $nuova))->assertOk();

        // L'informativa del sito non cambia prima del giorno
        $this->associazione->update(['privacy_policy_html' => '<p>Informativa di oggi</p>']);
        $this->come($this->admin)->post(route('privacy-registri.testi.store'), ['tipo' => 'informativa']);
        $informativa = VersioneTesto::allTenants()->where('tipo', 'informativa')->sole();
        $this->put(route('privacy-registri.testi.update', $informativa), ['titolo' => 'Informativa', 'testo' => '<p>Futura</p>', 'valida_dal' => '2027-03-01']);
        $this->get(route('privacy-registri.testi.show', $informativa))->assertDontSee('id="sul_sito"', false)->assertSee('Vale da un giorno futuro');
        $this->post(route('privacy-registri.testi.pubblica', $informativa), ['sul_sito' => '1'])->assertSessionHasErrors('testo');
        $this->assertSame('<p>Informativa di oggi</p>', $this->associazione->fresh()->privacy_policy_html);
    }

    public function test_chi_arriva_dopo_l_avviso_si_puo_avvisare(): void
    {
        $this->smtp();
        $senza = $this->socio(['nome' => 'Rosa', 'cognome' => 'Senza', 'email' => null]);
        $versione = $this->pubblica();
        $avvisa = fn () => $this->come($this->admin)->post(route('privacy-registri.testi.avvisa', $versione));
        $avvisa()->assertSessionHas('success');
        $inviato = $versione->fresh()->avviso_inviato_at;

        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->socio(['email' => 'nuovo@example.com']);
        $senza->update(['email' => 'rosa@example.com']);
        $this->come($this->admin)->get(route('privacy-registri.testi.show', $versione))->assertSee('Avvisa chi è arrivato dopo');
        $avvisa()->assertSessionHas('success', '2 email accodate: partono un po\' alla volta.');
        $avvisa()->assertSessionHas('warning');
        // Una sola a testa, e il promemoria si conta dal primo avviso
        $this->assertEqualsCanonicalizing(['anna@example.com', 'nuovo@example.com', 'rosa@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
        $this->assertEquals($inviato, $versione->fresh()->avviso_inviato_at);

        // Spostata su un'altra installazione la coda è vuota: si scrive solo a chi è diventato socio dopo
        EmailQueue::allTenants()->delete();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->socio(['email' => 'ultimo@example.com']);
        $avvisa()->assertSessionHas('success');
        $avvisa()->assertSessionHas('warning');
        $this->assertEqualsCanonicalizing(['nuovo@example.com', 'ultimo@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
    }

    public function test_un_avviso_che_non_raggiunge_nessuno_resta_da_mandare(): void
    {
        $this->smtp();
        $this->socio->update(['email' => null]);
        $versione = $this->pubblica();
        $avvisa = fn () => $this->come($this->admin)->post(route('privacy-registri.testi.avvisa', $versione));
        $avvisa()->assertSessionHas('warning');
        $this->assertNull($versione->fresh()->avviso_inviato_at);
        $this->socio->update(['email' => 'anna@example.com']);
        $avvisa()->assertSessionHas('success');
        $this->assertSame(['anna@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
    }

    public function test_una_versione_futura_gia_sostituita_non_si_legge(): void
    {
        $vale = $this->pubblica();
        [$sbagliata, $giusta] = array_map(function (string $titolo): VersioneTesto {
            $this->post(route('privacy-registri.testi.store'), ['tipo' => 'regolamento']);
            $bozza = VersioneTesto::allTenants()->whereNull('pubblicata_at')->sole();
            $this->put(route('privacy-registri.testi.update', $bozza), ['titolo' => $titolo, 'testo' => '<p>Nuovo</p>', 'valida_dal' => '2027-01-10'])->assertSessionHasNoErrors();
            $this->post(route('privacy-registri.testi.pubblica', $bozza), ['chiedi_presa_visione' => '1'])->assertSessionHas('success');

            return $bozza;
        }, ['Regolamento sbagliato', 'Regolamento giusto']);
        $this->get(route('privacy-registri.testi.show', $sbagliata))->assertSee('superata')->assertDontSee('ancora in vigore');

        $this->come($this->socio)->get(route('area-soci.documenti'))->assertSee('Regolamento interno')->assertSee('Regolamento giusto')->assertDontSee('Regolamento sbagliato');
        $this->post(route('area-soci.testi.conferma', $sbagliata))->assertNotFound();
        $this->get(route('area-soci.testi.show', $vale))->assertOk();
        Carbon::setTestNow('2027-01-10 12:00:00');
        $this->get(route('area-soci.testi.show', $vale))->assertNotFound();
        $this->get(route('area-soci.testi.show', $giusta))->assertOk();
    }

    public function test_per_un_minorenne_conferma_il_tutore(): void
    {
        [$figlio, $tutore, $tutela, $base] = $this->minorenne();
        $versione = $this->pubblica();

        // Un avviso che non può chiudere non gli compare
        $this->come($figlio)->get(route('area-soci.dashboard'))->assertOk()->assertDontSee('qualcosa da leggere');
        $this->get(route('area-soci.testi.show', $versione))->assertOk()->assertSee('risponde chi ne ha la tutela')->assertDontSee('Ho letto il testo');
        $this->post(route('area-soci.testi.conferma', $versione))->assertForbidden();
        $this->come($tutore)->get("/a/{$this->associazione->slug}/account")->assertOk()->assertSee('qualcosa da leggere e confermare per Leo Blu');
        $this->post("$base/testi/{$versione->id}")->assertRedirect(url("$base/documenti"));
        $presa = PresaVisione::allTenants()->sole();
        $this->assertSame([$figlio->id, $tutore->id, 'tutore', 'Ugo Blu (per Leo Blu)'], [$presa->socio_id, $presa->account_id, $presa->modo, $presa->confermata_da]);

        $tutela->update(['revocata_at' => now()]);
        $this->come($tutore)->get("$base/testi/{$versione->id}")->assertNotFound();
    }

    public function test_email_una_volta_sola_con_link_e_limite_orario(): void
    {
        [$figlio, , $tutela] = $this->minorenne();
        $this->socio(['email' => 'rifiuta@example.com', 'email_opt_out' => true]);
        $this->socio(['email' => 'cessato@example.com', 'stato' => Socio::STATO_RADIATO]);
        $letto = $this->socio(['email' => 'letto@example.com']);
        $versione = $this->pubblica();
        PresaVisione::allTenants()->create(['associazione_id' => $this->associazione->id, 'versione_id' => $versione->id, 'socio_id' => $letto->id, 'modo' => 'carta', 'confermata_at' => now()]);

        $avvisa = fn () => $this->come($this->admin)->post(route('privacy-registri.testi.avvisa', $versione), ['ricorda' => '1']);
        $avvisa()->assertSessionHas('error');
        $this->assertNull($versione->fresh()->avviso_inviato_at);
        $this->smtp(1);
        $avvisa()->assertSessionHas('success');
        $avvisa()->assertSessionHas('warning');
        // Per il minorenne scrive al tutore, non al suo indirizzo
        $this->assertEqualsCanonicalizing(['anna@example.com', 'ugo@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());

        // Aprire il link non conferma: serve il pulsante
        $anna = $this->link(EmailQueue::allTenants()->where('to_email', 'anna@example.com')->sole());
        $ugo = $this->link(EmailQueue::allTenants()->where('to_email', 'ugo@example.com')->sole());
        $this->esci();
        $this->get($anna)->assertOk()->assertSee('Ho letto il testo');
        $this->assertSame(1, PresaVisione::allTenants()->count());
        $this->post($anna)->assertRedirect();
        $this->get($anna)->assertOk()->assertSee('Letto e confermato')->assertDontSee('Ho letto il testo');
        $this->assertSame('link', PresaVisione::allTenants()->where('socio_id', $this->socio->id)->sole()->modo);
        $this->get(str_replace($this->socio->id, $figlio->id, $anna))->assertForbidden();
        $this->get($ugo)->assertOk()->assertSee('Leo Blu');
        $tutela->update(['revocata_at' => now()]);
        $this->post($ugo)->assertNotFound();
        $this->socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->get($anna)->assertNotFound();

        // La coda si ferma al limite orario
        $this->mock(TenantMailer::class)->shouldReceive('send')->once()->andReturn(['success' => true, 'error' => null]);
        $esito = app(EmailService::class)->processQueue($this->associazione->fresh());
        $this->assertSame([1, 1], [$esito['sent'], $esito['remaining']]);

        // Lo storico mostra l'email senza il link: chi lo legge non può confermare per un altro
        $log = EmailLog::allTenants()->sole();
        $this->assertStringContainsString('condivisi/testi', (string) $log->body_html);
        $corpo = $this->come($this->admin)->getJson(route('email-log.show', $log))->assertOk()->json('log.body_html');
        $this->assertStringContainsString('Leggi il testo', $corpo);
        $this->assertStringNotContainsString('condivisi/testi', $corpo);
    }

    public function test_il_link_del_tutore_si_chiude_quando_finisce_la_tutela(): void
    {
        [$figlio, , $tutela] = $this->minorenne(['tutore_nome' => 'Ugo Blu', 'tutore_email' => 'Ugo@example.com']);
        $this->socio->update(['email_opt_out' => true]);
        $this->smtp();
        $versione = $this->pubblica();
        $prese = app(PreseVisione::class);
        $this->come($this->admin)->post(route('privacy-registri.testi.avvisa', $versione))->assertSessionHas('success');
        $link = $this->link(EmailQueue::allTenants()->sole());
        $this->esci();
        $this->get($link)->assertOk()->assertSee('Leo Blu');

        // L'indirizzo è ancora nella scheda, ma la tutela è finita: scaduta o revocata
        foreach ([['valida_al' => '2026-11-09'], ['valida_al' => null, 'revocata_at' => now()]] as $fine) {
            $tutela->update($fine);
            $this->get($link)->assertNotFound();
            $this->post($link)->assertNotFound();
            $this->assertNull($prese->recapito($figlio->fresh()));
        }
        $this->assertSame(0, PresaVisione::allTenants()->count());

        // Subentra chi ha la tutela oggi
        $altro = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'eva@example.com']);
        Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $altro->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-11-01', 'verificata_at' => now()]);
        $this->assertSame('eva@example.com', $prese->recapito($figlio->fresh())['email'] ?? null);

        // Chi ha perso la tutela cambia l'email del suo account: il link vecchio resta chiuso
        Account::allTenants()->findOrFail($tutela->account_id)->update(['email' => 'ugo.nuovo@example.com']);
        $this->assertSame('eva@example.com', $prese->recapito($figlio->fresh())['email'] ?? null);
        $this->get($link)->assertNotFound();

        // Senza tutele finite vale l'indirizzo scritto dalla segreteria
        Tutela::query()->whereKey($tutela->id)->delete();
        $figlio->update(['tutore_email' => 'nonna@example.com']);
        $this->assertSame('nonna@example.com', $prese->recapito($figlio->fresh())['email'] ?? null);
    }

    public function test_promemoria_dopo_trenta_giorni_solo_se_scelto_e_una_volta(): void
    {
        $this->smtp();
        $con = $this->pubblica();
        $senza = $this->pubblica('codice_condotta', 'Codice di condotta');
        $this->come($this->admin)->post(route('privacy-registri.testi.avvisa', $con), ['ricorda' => '1']);
        $this->post(route('privacy-registri.testi.avvisa', $senza));
        $this->esci();
        $promemoria = fn (): int => EmailQueue::allTenants()->where('subject', 'like', 'Promemoria:%')->count();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->artisan('prese-visione:promemoria')->assertSuccessful();
        $this->assertSame(0, $promemoria());
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->artisan('prese-visione:promemoria')->assertSuccessful();
        $this->artisan('prese-visione:promemoria')->assertSuccessful();
        $this->assertSame(1, $promemoria());
        $this->assertStringContainsString('Regolamento interno', EmailQueue::allTenants()->where('subject', 'like', 'Promemoria:%')->sole()->subject);
    }

    public function test_registro_esportato_lettera_e_firma_su_carta(): void
    {
        $carta = $this->socio(['nome' => 'Rosa', 'cognome' => 'Senza', 'email' => null]);
        $versione = $this->pubblica();
        $this->come($this->socio)->post(route('area-soci.testi.conferma', $versione));

        $this->come($this->admin)->get(route('privacy-registri.testi.show', $versione))->assertOk()->assertSee('Manca la conferma di un socio')->assertSee('Rosa Senza')->assertSee('Senza email')->assertSee('Anna Neri');
        $csv = $this->get(route('privacy-registri.testi.esporta', $versione))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Anna Neri";Confermata;"10/11/2026 11:00"', $csv);
        $this->assertStringContainsString('"Rosa Senza";Manca', $csv);

        $this->post(route('privacy-registri.testi.lettera', $versione))->assertSessionHasNoErrors()->assertRedirect(route('lettere.show', $lettera = Lettera::allTenants()->sole()));
        $this->assertSame([$carta->id], $lettera->destinatari()->pluck('socio_id')->all());
        $this->assertStringContainsString('Regole di Regolamento interno', $lettera->testo);
        $this->post(route('privacy-registri.testi.carta', $versione), ['socio_id' => $carta->id])->assertSessionHas('success');
        $this->post(route('privacy-registri.testi.carta', $versione), ['socio_id' => $carta->id])->assertSessionHas('warning');
        $this->assertSame([$this->admin->id, 'carta'], array_values(PresaVisione::allTenants()->where('socio_id', $carta->id)->sole()->only(['registrata_da', 'modo'])));
    }

    public function test_un_consenso_facoltativo_con_testo_nuovo_si_chiede_di_nuovo(): void
    {
        $consensi = fn (string $testo) => $this->associazione->fresh()->impostazioni(ModuliSettings::class)->aggiorna(['consensi' => [
            ['chiave' => 'foto', 'testo' => $testo, 'obbligatorio' => false], ['chiave' => 'statuto', 'testo' => $testo.' statuto', 'obbligatorio' => true],
        ]]);
        $consensi('Potete usare le mie foto');
        foreach (['foto' => 'Potete usare le mie foto', 'statuto' => 'Vecchio'] as $chiave => $testo) {
            Consenso::allTenants()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'chiave' => $chiave, 'testo' => $testo, 'accettato' => true, 'origine' => 'preiscrizione']);
        }
        $consensi('Potete usare le mie foto sul sito');

        // Spento in partenza
        $this->come($this->socio->fresh())->get(route('area-soci.documenti'))->assertDontSee('foto sul sito');
        $this->come($this->admin)->put(route('privacy-registri.testi.impostazioni'), ['richiedi_consensi' => '1'])->assertSessionHas('success');
        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->come($this->socio->fresh())->get(route('area-soci.documenti'))->assertSee('Potete usare le mie foto sul sito')->assertDontSee('sito statuto');
        $this->post(route('area-soci.consensi.rispondi'), ['chiave' => 'statuto', 'risposta' => '1'])->assertSessionHas('warning');
        $this->post(route('area-soci.consensi.rispondi'), ['chiave' => 'foto', 'risposta' => '0'])->assertSessionHas('success');
        $this->post(route('area-soci.consensi.rispondi'), ['chiave' => 'foto', 'risposta' => '1'])->assertSessionHas('warning');
        $righe = Consenso::allTenants()->where('chiave', 'foto')->orderBy('created_at')->get();
        $this->assertSame([true, false], $righe->pluck('accettato')->all());
        $this->assertSame('Potete usare le mie foto sul sito', $righe->last()->testo);
    }

    public function test_permessi_e_altra_associazione(): void
    {
        $versione = $this->pubblica();
        $altra = Associazione::factory()->create();
        $estraneo = $this->admin($altra->id);
        $this->come($estraneo)->get(route('privacy-registri.testi'))->assertOk()->assertDontSee('Regolamento interno');
        $this->get(route('privacy-registri.testi.show', $versione))->assertNotFound();
        $this->get(route('privacy-registri.testi.esporta', $versione))->assertNotFound();
        $this->post(route('privacy-registri.testi.avvisa', $versione))->assertNotFound();
        $socioAltrui = $this->socio(['associazione_id' => $altra->id]);
        $this->come($socioAltrui)->get(route('area-soci.testi.show', $versione))->assertNotFound();
        $this->come($this->admin)->post(route('privacy-registri.testi.carta', $versione), ['socio_id' => $socioAltrui->id])->assertSessionHas('warning');
        $this->assertSame(0, PresaVisione::allTenants()->count());

        $volontario = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'volontario']);
        $volontario->assignRole('volontario');
        $this->come($volontario)->get(route('privacy-registri.testi'))->assertForbidden();
        $this->post(route('privacy-registri.testi.store'), ['tipo' => 'regolamento'])->assertForbidden();
        $this->post(route('privacy-registri.testi.pubblica', $versione))->assertForbidden();
    }

    public function test_dati_personali_unione_e_riduzione(): void
    {
        $versione = $this->pubblica();
        $this->come($this->socio)->post(route('area-soci.testi.conferma', $versione));
        $this->assertSame('Regolamento interno', app(DatiPersonali::class)->socio($this->socio)['prese_visione'][0]['testo']);

        $principale = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri']);
        $this->come($this->admin);
        app(MergeSociService::class)->merge($principale, $this->socio);
        $presa = PresaVisione::allTenants()->sole();
        $this->assertSame($principale->id, $presa->socio_id);
        app(AnonimizzaSocio::class)->riduci($principale->fresh());
        $this->assertNull($presa->fresh()->confermata_da);
        $this->assertNotNull($presa->fresh()->confermata_at);
    }
}
