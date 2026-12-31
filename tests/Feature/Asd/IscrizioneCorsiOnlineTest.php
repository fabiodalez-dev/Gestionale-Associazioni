<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\DistintaSepa;
use App\Models\IscrizioneCorso;
use App\Models\MandatoSepa;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Asd\IscrizioneCorsoNotification;
use App\Services\Asd\CorsiService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\AttivitaPagate;
use App\Services\Quote\CalcoloQuota;
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Iscrizione ai corsi dal sito e dall'area soci: catalogo, regole, tutore,
 * approvazione, lista d'attesa, posto liberato se non si paga.
 */
class IscrizioneCorsiOnlineTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    private Account $account;

    private Corso $corso;

    private PianoAbbonamento $piano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-09-10 10:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
        $this->socio = $this->nuovoSocio();
        $this->account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $this->corso = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Inglese', 'stato' => Corso::STATO_ATTIVO, 'data_inizio' => '2026-10-01', 'data_fine' => '2027-05-31',
            'sul_sito' => true, 'iscrizioni_online' => true, 'iscrizioni_approvazione' => false, 'iscrizioni_giorni_pagamento' => 5]);
        $this->piano = $this->piano();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function nuovoSocio(array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    /** @param  array<string, mixed>  $altro */
    private function piano(array $altro = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->create($altro + ['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'nome' => 'Anno intero', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 8, 'prezzo' => 200]);
    }

    private function url(string $coda = ''): string
    {
        return "/a/{$this->associazione->slug}/corsi{$coda}";
    }

    private function iscrivi(Socio $socio, ?Corso $corso = null): TestResponse
    {
        return $this->actingAs($socio, 'socio')->post('/area-soci/corsi/'.($corso ?? $this->corso)->id, ['piano_id' => $this->piano->id]);
    }

    private function unica(?Socio $socio = null): IscrizioneCorso
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', ($socio ?? $this->socio)->id)->sole();
    }

    private function assertAvvisato(string $email, string $esito): void
    {
        Notification::assertSentOnDemand(IscrizioneCorsoNotification::class, fn (IscrizioneCorsoNotification $n, array $canali, AnonymousNotifiable $a): bool => $a->routes['mail'] === $email && $n->esito === $esito);
    }

    public function test_catalogo_mostra_solo_i_corsi_scelti(): void
    {
        Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Riservato', 'stato' => Corso::STATO_ATTIVO]);
        $bozza = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Bozza', 'stato' => Corso::STATO_BOZZA, 'sul_sito' => true]);

        $this->get($this->url())->assertOk()->assertSee('Inglese')->assertDontSee('Riservato')->assertDontSee('Bozza');
        $this->get($this->url('/'.$this->corso->id))->assertOk()->assertSee('Anno intero')->assertSee('Accedi')->assertDontSee('name="piano_id"', false);
        $this->get($this->url('/'.$bozza->id))->assertNotFound();
        $this->post($this->url('/'.$this->corso->id), ['piano_id' => $this->piano->id])->assertRedirect();
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());

        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $altra->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
        $this->get("/a/{$altra->slug}/corsi/{$this->corso->id}")->assertNotFound();

        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => false]);
        $this->get($this->url())->assertNotFound();
    }

    public function test_un_adulto_si_iscrive_dal_sito_e_trova_la_quota_da_pagare(): void
    {
        $this->actingAs($this->account, 'account')->get($this->url('/'.$this->corso->id))->assertOk()->assertSee('name="piano_id"', false);
        $this->post($this->url('/'.$this->corso->id), ['per' => 'me', 'piano_id' => $this->piano->id])->assertSessionHasNoErrors()
            ->assertRedirect(route('pubblico.account.tessera', $this->associazione->slug));

        $iscrizione = $this->unica();
        $this->assertSame([IscrizioneCorso::STATO_ATTIVA, true, '2026-09-15'], [$iscrizione->stato, $iscrizione->online, $iscrizione->paga_entro->toDateString()]);
        $this->assertTrue($iscrizione->quota->hasValidPaymentToken());
        $this->assertAvvisato($this->socio->email, IscrizioneCorso::STATO_ATTIVA);

        $this->post($this->url('/'.$this->corso->id), ['per' => 'me', 'piano_id' => $this->piano->id])->assertSessionHasErrors();
        $this->assertSame(1, Quota::query()->withoutGlobalScopes()->count());
    }

    public function test_il_tutore_iscrive_solo_i_suoi_minori(): void
    {
        $figlia = $this->nuovoSocio(['nome' => 'Sara', 'data_nascita' => '2015-03-03', 'tutore_nome' => 'Anna', 'tutore_email' => 'anna@example.com']);
        $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'socio_id' => $figlia->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
        $altroAccount = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->account, 'account')->get($this->url('/'.$this->corso->id))->assertSee('Sara');
        $this->post($this->url('/'.$this->corso->id), ['per' => $tutela->id, 'piano_id' => $this->piano->id])->assertRedirect(route('pubblico.account.tutele.show', [$this->associazione->slug, $tutela->id]));
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica($figlia)->stato);
        $this->assertAvvisato('anna@example.com', IscrizioneCorso::STATO_ATTIVA);

        $this->actingAs($altroAccount, 'account')->post($this->url('/'.$this->corso->id), ['per' => $tutela->id, 'piano_id' => $this->piano->id])->assertForbidden();
        $this->post($this->url('/'.$this->corso->id), ['per' => 'me', 'piano_id' => $this->piano->id])->assertForbidden();
        $tutela->update(['revocata_at' => now()]);
        $this->actingAs($this->account, 'account')->post($this->url('/'.$this->corso->id), ['per' => $tutela->id, 'piano_id' => $this->piano->id])->assertForbidden();
    }

    public function test_eta_date_piano_e_stato_del_socio(): void
    {
        $this->corso->update(['eta_min' => 14, 'eta_max' => 30]);
        $this->iscrivi($this->socio)->assertSessionHasErrors('corso');
        // 14 anni compiuti prima dell'inizio del corso, non ancora oggi
        $giovane = $this->nuovoSocio(['data_nascita' => '2012-09-20']);
        $this->iscrivi($giovane)->assertSessionHasNoErrors();
        $this->corso->update(['eta_min' => null, 'eta_max' => null, 'iscrizioni_dal' => '2026-09-11']);
        $this->iscrivi($this->socio)->assertSessionHasErrors('corso');
        $this->corso->update(['iscrizioni_dal' => null, 'iscrizioni_al' => '2026-09-09']);
        $this->iscrivi($this->socio)->assertSessionHasErrors('corso');
        $this->corso->update(['iscrizioni_al' => '2026-09-10']);

        $this->actingAs($this->socio, 'socio')->post("/area-soci/corsi/{$this->corso->id}")->assertSessionHasErrors('piano_id');
        $estraneo = $this->piano(['corso_id' => null, 'nome' => 'Regalo', 'prezzo' => 1]);
        $this->post("/area-soci/corsi/{$this->corso->id}", ['piano_id' => $estraneo->id])->assertSessionHasErrors('piano_id');
        $this->iscrivi($this->nuovoSocio(['stato' => Socio::STATO_SOSPESO]))->assertSessionHasErrors('corso');
        $this->iscrivi($this->socio)->assertSessionHasNoErrors();
        $this->get('/area-soci/corsi')->assertOk()->assertSee('Da pagare entro il 15/09/2026');
        // Annullata dalla segreteria: resta iscritto e non deve più niente
        Quota::ovunque()->where('socio_id', $this->socio->id)->sole()->forceFill(['annullata_at' => now()])->save();
        $this->get('/area-soci/corsi')->assertOk()->assertSee('Le mie iscrizioni')->assertDontSee('Da pagare entro');
    }

    public function test_con_approvazione_non_c_e_quota_finche_la_segreteria_non_accetta(): void
    {
        $this->corso->update(['iscrizioni_approvazione' => true, 'capienza' => 1]);
        $altro = $this->nuovoSocio();
        $this->iscrivi($this->socio)->assertSessionHasNoErrors();
        $this->iscrivi($altro)->assertSessionHasNoErrors();
        $this->assertSame([IscrizioneCorso::STATO_IN_APPROVAZIONE, null], [$this->unica()->stato, $this->unica()->quota_id]);
        $this->assertSame(0, app(CorsiService::class)->postiOccupati($this->corso));

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get("/corsi/{$this->corso->id}")->assertOk()->assertSee('Da approvare');
        $url = fn (Socio $s) => "/corsi/{$this->corso->id}/iscrizioni/{$this->unica($s)->id}";
        $this->put($url($this->socio), ['stato' => 'attiva'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->unica()->quota_id);
        $this->assertSame('2026-09-15', $this->unica()->paga_entro->toDateString());
        $this->put($url($this->socio), ['stato' => 'in_approvazione'])->assertSessionHasErrors('stato');
        // Un solo posto: la seconda va in attesa o si rifiuta
        $this->put($url($altro), ['stato' => 'attiva'])->assertSessionHasErrors('stato');
        $this->put($url($altro), ['stato' => 'ritirata'])->assertSessionHasNoErrors();
        $this->assertAvvisato($altro->email, IscrizioneCorso::STATO_RITIRATA);
    }

    public function test_posto_non_pagato_si_libera_e_va_al_primo_in_attesa(): void
    {
        $this->corso->update(['capienza' => 1]);
        $secondo = $this->nuovoSocio();
        $this->iscrivi($this->socio);
        $this->iscrivi($secondo);
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $this->unica($secondo)->stato);

        // Entro il termine non succede nulla, né finché un pagamento aperto può ancora arrivare
        Carbon::setTestNow('2026-09-15 20:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        CalcoloQuota::checkoutAperto($this->unica()->quota);
        Carbon::setTestNow('2026-09-16 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica()->stato);

        Carbon::setTestNow('2026-09-17 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->count());
        $this->assertSame(0, Quota::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->count());
        $this->assertSame([IscrizioneCorso::STATO_ATTIVA, '2026-09-22'], [$this->unica($secondo)->stato, $this->unica($secondo)->paga_entro->toDateString()]);
        $this->assertAvvisato($this->socio->email, IscrizioneCorsoNotification::ESITO_LIBERATO);
        $this->assertAvvisato($secondo->email, IscrizioneCorso::STATO_ATTIVA);

        // Chi ha pagato resta, e può riprovare chi ha perso il posto
        $this->unica($secondo)->quota->forceFill(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2026-09-18'])->save();
        Carbon::setTestNow('2026-09-30 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame([IscrizioneCorso::STATO_ATTIVA, null], [$this->unica($secondo)->stato, $this->unica($secondo)->paga_entro]);
        $this->iscrivi($this->socio)->assertSessionHasNoErrors();
    }

    public function test_ritiro_riattivazione_e_nuova_richiesta(): void
    {
        $corsi = app(CorsiService::class);
        $this->iscrivi($this->socio);
        // Il link mandato per email non è un pagamento: il ritiro toglie la quota
        $corsi->cambiaStato($this->unica(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame(0, Quota::query()->withoutGlobalScopes()->count());
        // Il corso non era cominciato e non c'è nulla da pagare: si può rifare
        $this->iscrivi($this->socio)->assertSessionHasNoErrors();
        $corsi->cambiaStato($this->unica(), IscrizioneCorso::STATO_RITIRATA);
        // Chi ha già frequentato passa dalla segreteria
        $this->unica()->forceFill(['attivata_at' => now()])->save();
        $this->iscrivi($this->socio)->assertSessionHasErrors(['socio_id' => 'L\'iscrizione a questo corso è stata ritirata: per tornare scrivi alla segreteria.']);
        $this->unica()->forceFill(['attivata_at' => null])->save();

        // Riattivata a termine passato: ha di nuovo cinque giorni
        Carbon::setTestNow('2026-09-20 12:00:00');
        $corsi->cambiaStato($this->unica(), IscrizioneCorso::STATO_ATTIVA);
        $this->assertSame('2026-09-25', $this->unica()->paga_entro->toDateString());
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica()->stato);

        // Con i corsi spenti nessuno perde il posto
        Carbon::setTestNow('2026-09-28 12:00:00');
        $this->associazione->fresh()->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => false]);
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica()->stato);
        $this->associazione->fresh()->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);

        // Una richiesta non accettata si può rifare; accettata dopo un rifiuto, la persona lo sa
        $this->corso->update(['iscrizioni_approvazione' => true]);
        $altro = $this->nuovoSocio();
        $this->iscrivi($altro);
        $corsi->cambiaStato($this->unica($altro), IscrizioneCorso::STATO_RITIRATA);
        $this->iscrivi($altro)->assertSessionHasNoErrors();
        $this->assertSame(IscrizioneCorso::STATO_IN_APPROVAZIONE, $this->unica($altro)->stato);
        $corsi->cambiaStato($this->unica($altro), IscrizioneCorso::STATO_RITIRATA);
        $corsi->cambiaStato($this->unica($altro), IscrizioneCorso::STATO_ATTIVA);
        $this->assertAvvisato($altro->email, IscrizioneCorso::STATO_ATTIVA);
    }

    public function test_chi_aspettava_una_settimana_finita_non_viene_addebitato(): void
    {
        $this->corso->update(['tipo' => Corso::TIPO_CENTRO_ESTIVO]);
        $settimana = PeriodoCorso::query()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'nome' => 'Settimana 1', 'data_inizio' => '2026-09-12', 'data_fine' => '2026-09-16', 'prezzo' => 50, 'posti' => 1]);
        $secondo = $this->nuovoSocio();
        foreach ([$this->socio, $secondo] as $socio) {
            $this->actingAs($socio, 'socio')->post("/area-soci/corsi/{$this->corso->id}", ['periodi_scelti' => [$settimana->id]])->assertSessionHasNoErrors();
        }
        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame([IscrizioneCorso::STATO_LISTA_ATTESA, 0], [$this->unica($secondo)->stato, Quota::query()->withoutGlobalScopes()->count()]);
    }

    public function test_carnet_non_pagato_si_annulla_solo_se_mai_usato(): void
    {
        $this->piano->update(['tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 5]);
        $secondo = $this->nuovoSocio();
        $this->iscrivi($this->socio);
        $this->iscrivi($secondo);
        $usato = Carnet::query()->withoutGlobalScopes()->where('socio_id', $secondo->id)->sole();
        $usato->movimenti()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'scalo', 'quantita' => -1]);
        $usato->update(['ingressi_residui' => 4]);

        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->count());
        $this->assertSame(Carnet::STATO_ANNULLATO, Carnet::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->sole()->stato);
        $this->assertSame([IscrizioneCorso::STATO_ATTIVA, null], [$this->unica($secondo)->stato, $this->unica($secondo)->paga_entro]);
        $this->assertSame(Carnet::STATO_ATTIVO, $usato->fresh()->stato);
    }

    public function test_il_link_per_pagare_segue_il_termine(): void
    {
        $corsi = app(CorsiService::class);
        $this->iscrivi($this->socio);
        $link = $this->unica()->quota->payment_token;
        $corsi->cambiaStato($this->unica(), IscrizioneCorso::STATO_SOSPESA);
        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->assertFalse($this->unica()->quota->hasValidPaymentToken());
        Notification::fake();
        $corsi->cambiaStato($this->unica(), IscrizioneCorso::STATO_ATTIVA);
        $this->assertAvvisato($this->socio->email, IscrizioneCorso::STATO_ATTIVA);
        $iscrizione = $this->unica();
        $this->assertSame([$link, '2026-09-25', '2026-09-25'], [$iscrizione->quota->payment_token, $iscrizione->paga_entro->toDateString(), $iscrizione->quota->payment_token_expires->toDateString()]);
        $this->actingAs($this->socio, 'socio')->get(route('pagamento.show', $link))->assertOk();

        // Cambiati i periodi, la quota è nuova e si paga online
        $settimana = fn (string $nome, string $dal, string $al): PeriodoCorso => PeriodoCorso::query()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'nome' => $nome, 'data_inizio' => $dal, 'data_fine' => $al, 'prezzo' => 50, 'posti' => 5]);
        [$prima, $seconda] = [$settimana('Settimana 1', '2026-10-05', '2026-10-09'), $settimana('Settimana 2', '2026-10-12', '2026-10-16')];
        $altro = $this->nuovoSocio();
        $this->actingAs($altro, 'socio')->post("/area-soci/corsi/{$this->corso->id}", ['periodi_scelti' => [$prima->id]])->assertSessionHasNoErrors();
        $corsi->modificaPeriodi($this->unica($altro), [$prima->id, $seconda->id]);
        $this->assertSame('100.00', $this->unica($altro)->quota->importo);
        $this->assertTrue($this->unica($altro)->quota->hasValidPaymentToken());

        // Quota rifatta mentre l'iscrizione è sospesa: il link arriva alla riattivazione
        $corsi->cambiaStato($this->unica($altro), IscrizioneCorso::STATO_SOSPESA);
        $corsi->modificaPeriodi($this->unica($altro), [$prima->id]);
        $this->assertNull($this->unica($altro)->quota->payment_token);
        Notification::fake();
        $corsi->cambiaStato($this->unica($altro), IscrizioneCorso::STATO_ATTIVA);
        $this->assertTrue($this->unica($altro)->quota->hasValidPaymentToken());
        $this->assertAvvisato($altro->email, IscrizioneCorso::STATO_ATTIVA);
    }

    public function test_con_un_addebito_in_banca_il_posto_resta(): void
    {
        $this->iscrivi($this->socio);
        $quota = $this->unica()->quota;
        $mandato = MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'riferimento' => 'M1', 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Prova', 'firmato_il' => '2026-09-01']);
        $distinta = DistintaSepa::query()->create(['associazione_id' => $this->associazione->id, 'messaggio' => 'D1', 'addebito_il' => '2026-09-25', 'totale' => 200]);
        $addebito = AddebitoSepa::query()->create(['associazione_id' => $this->associazione->id, 'distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $quota->id, 'importo' => 200, 'descrizione' => 'Quota', 'esito' => AddebitoSepa::ESITO_IN_CORSO]);
        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica()->stato);
        app(CorsiService::class)->cambiaStato($this->unica(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertModelExists($quota);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->actingAs($admin, 'web')->withSession(['associazione_id' => $this->associazione->id])->delete(route('quote.destroy', $quota))
            ->assertSessionHas('error', 'La quota ha un addebito SEPA in corso: aspetta l\'esito della banca.');
        $this->assertModelExists($quota);

        // Addebito respinto: il posto torna libero
        app(CorsiService::class)->cambiaStato($this->unica(), IscrizioneCorso::STATO_ATTIVA);
        $addebito->update(['esito' => AddebitoSepa::ESITO_INSOLUTO]);
        Carbon::setTestNow('2026-09-30 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    public function test_pagata_il_posto_e_suo_anche_se_poi_la_banca_restituisce_l_addebito(): void
    {
        $this->iscrivi($this->socio);
        $quota = $this->unica()->quota;
        $this->assertNotNull($this->unica()->paga_entro);
        $mandato = MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'riferimento' => 'M1', 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Prova', 'firmato_il' => '2026-09-01']);
        $distinta = DistintaSepa::query()->create(['associazione_id' => $this->associazione->id, 'messaggio' => 'D1', 'addebito_il' => '2026-09-12', 'totale' => 200]);
        $addebito = AddebitoSepa::query()->create(['associazione_id' => $this->associazione->id, 'distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $quota->id, 'importo' => 200, 'descrizione' => 'Inglese', 'esito' => AddebitoSepa::ESITO_IN_CORSO]);
        Carbon::setTestNow('2026-09-13 10:00:00');
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->actingAs($admin, 'web')->withSession(['associazione_id' => $this->associazione->id]);
        $this->post(route('sepa.esito', $distinta))->assertSessionHasNoErrors();
        $this->assertTrue($quota->fresh()->isPagata());
        $this->assertNull($this->unica()->paga_entro);

        $risposta = $this->post(route('sepa.contesta', $addebito), ['data' => '2026-09-13'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Resta valida l\'iscrizione a Inglese', (string) $risposta->getSession()->get('success'));
        $this->assertNull($quota->fresh()->data_pagamento);
        // Il termine di prima è passato, ma decide la segreteria
        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica()->stato);
        $this->assertDatabaseHas('storico_attivita_socio', ['socio_id' => $this->socio->id, 'tipo_attivita' => 'Pagamento restituito']);
    }

    public function test_pagato_il_carnet_il_posto_e_suo(): void
    {
        $this->piano->update(['tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 5]);
        $this->iscrivi($this->socio);
        $quota = $this->unica()->quota;
        $this->assertSame([Quota::CATEGORIA_CARNET, true], [$quota?->categoria, $this->unica()->paga_entro !== null]);
        app(PaymentService::class)->registerOfflinePayment($quota, 'contanti', '2026-09-10');
        $this->assertNull($this->unica()->paga_entro);
        // L'incasso torna indietro: il posto resta, e la segreteria sa di quale iscrizione si parla
        $quota->fresh()->forceFill(['data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE])->save();
        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->artisan('corsi:libera-posti')->assertSuccessful();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->unica()->stato);
        $this->assertSame('l\'iscrizione a Inglese', AttivitaPagate::origine($quota->fresh())?->nomeAttivita());
        // Ritirata: non c'è più niente che resti valido
        $this->unica()->forceFill(['stato' => IscrizioneCorso::STATO_RITIRATA])->save();
        $this->assertNull(AttivitaPagate::origine($quota->fresh())?->nomeAttivita());
        // Un carnet comprato senza un corso non ne ha
        $this->assertNull(AttivitaPagate::origine(Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'riferimento_type' => (new Carnet)->getMorphClass(), 'riferimento_id' => (string) str()->uuid()])));
    }

    public function test_il_pagamento_allo_sportello_toglie_il_termine_e_quello_di_una_quota_a_mano_non_tocca_niente(): void
    {
        $this->iscrivi($this->socio);
        $aMano = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'categoria' => Quota::CATEGORIA_CORSO, 'data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE]);
        app(PaymentService::class)->registerOfflinePayment($aMano, 'contanti', '2026-09-10');
        $this->assertNotNull($this->unica()->paga_entro);
        app(PaymentService::class)->registerOfflinePayment($this->unica()->quota, 'contanti', '2026-09-10');
        $this->assertNull($this->unica()->paga_entro);
    }
}
