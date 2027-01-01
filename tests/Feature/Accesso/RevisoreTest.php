<?php

namespace Tests\Feature\Accesso;

use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\CompensoIstruttore;
use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\FatturaEmessa;
use App\Models\Istruttore;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Notifications\Operativita\PromemoriaAttivitaNotification;
use App\Notifications\Struttura\AccessoInScadenzaNotification;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Carica «Revisore o consulente»: vede i conti senza i recapiti delle persone,
 * non scrive, e può avere una data di fine controllata a ogni richiesta.
 */
class RevisoreTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Socio $socia;

    private Utente $revisore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-04-10 09:00:00');
        $this->configuraTenant();
        $this->admin->update(['nome' => 'Irma', 'cognome' => 'Donati']);
        $this->associazione->update(['attiva' => true]);
        $this->associazione->impostazioni(AsdSettings::class)->aggiorna(['attiva' => true]);
        $this->socia = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi', 'codice_fiscale' => 'BNCLCU80A41H501X', 'email' => 'chi-dona@example.org']);
        $this->revisore = $this->staff('revisore');
        $this->come($this->revisore);
    }

    private function staff(string ...$cariche): Utente
    {
        // Nome fisso: a caso potrebbe uscire quello della socia, che qui si cerca nelle pagine
        $utente = Utente::factory()->operatore()->create(['nome' => 'Ugo', 'cognome' => 'Ferrante', 'associazione_id' => $this->associazione->id, 'password_hash' => 'Password-di-prova-1']);
        $utente->syncRoles($cariche);

        return $utente;
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente->fresh())->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_vede_i_conti_e_non_l_anagrafica(): void
    {
        foreach (['prima-nota.index', 'conti.index', 'rendiconto-cassa.index', 'fatture.index', 'fatture-ricevute.index', 'compensi-istruttori.index', 'verbali.index', 'fascicolo.index'] as $rotta) {
            $this->get(route($rotta))->assertOk();
        }
        $this->get(route('soci.show', $this->socia))->assertForbidden();
        foreach (['soci.index', 'quote.index', 'istruttori.index', 'protocollo.index', 'configurazioni.index', 'ruoli.index', 'eventi.index'] as $rotta) {
            $this->get(route($rotta))->assertForbidden();
        }
        // Menu, pagina iniziale e ricerca
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('soci.index'), false)->assertDontSee(route('attivita-admin.index'), false)
            ->assertDontSee('Prossimi eventi')->assertSee(route('compensi-istruttori.index'), false)->assertSee(route('fascicolo.index'), false);
        $this->getJson(route('ricerca-globale', ['q' => 'Bianchi']))->assertOk()->assertDontSee('Lucia')->assertDontSee($this->socia->id);
    }

    public function test_i_verbali_si_leggono_ma_i_moduli_con_i_soci_non_arrivano(): void
    {
        $verbale = Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Assemblea di marzo', 'numero' => 1, 'anno' => 2027, 'data_riunione' => '2027-03-01', 'tipo_riunione' => 'Assemblea Ordinaria']);
        $this->get(route('verbali.index', ['edit' => $verbale->id]))->assertOk()->assertSee('Assemblea di marzo')->assertDontSee('Bianchi')->assertDontSee('verbaleModal');
        $this->come($this->staff('segretario'));
        $this->get(route('verbali.index'))->assertOk()->assertSee('Bianchi')->assertSee('verbaleModal');
    }

    public function test_le_attivita_interne_restano_chiuse_e_agli_altri_no(): void
    {
        $attivita = AttivitaAdmin::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Chiamare Lucia']);
        $this->get(route('attivita-admin.index'))->assertForbidden();
        $this->post(route('attivita-admin.store'), ['titolo' => 'Nuova'])->assertForbidden();
        $this->delete(route('attivita-admin.destroy', $attivita))->assertForbidden();
        $this->assertSame(1, AttivitaAdmin::query()->count());

        foreach (['tesoriere', 'consigliere', 'addetto_checkin', 'volontario'] as $carica) {
            $this->come($this->staff($carica));
            $this->get(route('attivita-admin.index'))->assertOk()->assertSee('Chiamare Lucia');
        }
    }

    public function test_un_attivita_non_si_assegna_a_chi_non_la_puo_aprire(): void
    {
        Notification::fake();
        $tesoriere = $this->staff('tesoriere');
        $uscito = $this->staff('tesoriere');
        $uscito->update(['accesso_fino_al' => '2027-04-09']);
        $this->come($tesoriere);
        $this->assertSame([$tesoriere->id], $this->get(route('attivita-admin.index'))->assertOk()->viewData('utenti')->where('ruolo', Utente::RUOLO_OPERATORE)->pluck('id')->all());
        foreach ([$this->revisore, $uscito] as $utente) {
            $this->post(route('attivita-admin.store'), ['titolo' => 'Chiamare Lucia', 'assegnatario_id' => $utente->id])->assertSessionHasErrors('assegnatario_id');
        }
        $this->post(route('attivita-admin.store'), ['titolo' => 'Chiamare Lucia', 'assegnatario_id' => $tesoriere->id])->assertSessionHasNoErrors();

        // Assegnata quando la carica era un'altra: il promemoria non parte
        AttivitaAdmin::query()->sole()->update(['scadenza' => OraItaliana::giorno()]);
        AttivitaAdmin::factory()->create(['associazione_id' => $this->associazione->id, 'scadenza' => OraItaliana::giorno(), 'assegnatario_id' => $this->revisore->id]);
        $this->artisan('attivita:promemoria')->assertSuccessful();
        Notification::assertSentTo($tesoriere, PromemoriaAttivitaNotification::class);
        Notification::assertNotSentTo($this->revisore, PromemoriaAttivitaNotification::class);
    }

    public function test_rimborsi_sportivi_i_nomi_si_i_codici_fiscali_no(): void
    {
        RimborsoSpese::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socia->id, 'tipo' => RimborsoSpese::TIPO_FORFETTARIO, 'descrizione' => 'Torneo', 'manifestazione' => 'Torneo', 'data_manifestazione' => '2027-03-06', 'voci' => [], 'totale' => 100, 'stato' => RimborsoSpese::STATO_APPROVATO]);
        $periodo = ['anno' => 2027, 'trimestre' => 1];
        $this->get(route('rimborsi-sportivi.index', $periodo))->assertOk()->assertSee('Bianchi')->assertDontSee('BNCLCU80A41H501X')->assertDontSee($this->socia->id)->assertDontSee(route('rimborsi-sportivi.export', $periodo));
        $this->get(route('rimborsi-sportivi.export', $periodo))->assertForbidden();

        $this->come($this->staff('tesoriere'));
        $this->get(route('rimborsi-sportivi.index', $periodo))->assertOk()->assertSee('rimborsi-sportivi/export', false);
        $this->assertStringContainsString('BNCLCU80A41H501X', $this->get(route('rimborsi-sportivi.export', $periodo))->assertOk()->streamedContent());
    }

    public function test_donazioni_senza_email_e_codice_fiscale(): void
    {
        Donazione::factory()->pagata()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Lucia Bianchi', 'donatore_email' => 'chi-dona@example.org']);
        DonazioneRicorrente::query()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => '', 'donatore_email' => 'ida@example.org', 'importo' => 10, 'stato' => DonazioneRicorrente::STATO_ATTIVA]);
        $this->get(route('donazioni.index'))->assertOk()->assertSee('Lucia Bianchi')->assertDontSee('chi-dona@example.org')->assertDontSee('ida@example.org');

        $this->come($this->staff('tesoriere'));
        $this->get(route('donazioni.index'))->assertOk()->assertSee('chi-dona@example.org')->assertSee('ida@example.org');
    }

    public function test_compensi_e_fatture_senza_recapiti(): void
    {
        $istruttore = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri', 'codice_fiscale' => 'NREDAA80A41H501Z']);
        $compenso = CompensoIstruttore::query()->create(['associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttore->id, 'periodo_dal' => '2027-02-01', 'periodo_al' => '2027-02-28', 'importo_ore' => 120, 'importo_totale' => 120, 'data_pagamento' => '2027-03-01']);
        $this->get(route('compensi-istruttori.index', ['anno' => 2027]))->assertOk()->assertSee('Neri')->assertDontSee(route('istruttori.show', $istruttore), false);
        $this->get(route('compensi-istruttori.show', $compenso))->assertOk()->assertDontSee(route('istruttori.show', $istruttore), false);
        $csv = $this->get(route('compensi-istruttori.export', ['anno' => 2027]))->assertOk()->streamedContent();
        $this->assertStringContainsString('Neri', $csv);
        $this->assertStringNotContainsString('Codice fiscale', $csv);
        $this->assertStringNotContainsString('NREDAA80A41H501Z', $csv);
        $this->get(route('istruttori.show', $istruttore))->assertForbidden();

        $fattura = FatturaEmessa::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2027-03-01', 'righe' => [], 'aliquota_iva' => 0, 'cliente' => ['nome' => 'Lucia Bianchi', 'indirizzo' => 'Via Riservata 3', 'partita_iva' => '01234567890', 'codice_fiscale' => 'BNCLCU80A41H501X']]);
        $fattura->forceFill(['stato' => FatturaEmessa::STATO_EMESSA, 'anno' => 2027, 'numero' => 1, 'xml' => '<x>BNCLCU80A41H501X</x>'])->saveQuietly();
        $this->get(route('fatture.show', $fattura))->assertOk()->assertSee('Lucia Bianchi')->assertSee('01234567890')->assertDontSee('Via Riservata 3')->assertDontSee('BNCLCU80A41H501X')->assertDontSee(route('fatture.xml', $fattura), false);
        $this->get(route('fatture.xml', $fattura))->assertForbidden();
        $this->get(route('fatture.pdf', $fattura))->assertOk();

        $this->come($this->staff('tesoriere'));
        $this->get(route('fatture.show', $fattura))->assertOk()->assertSee('Via Riservata 3')->assertSee('BNCLCU80A41H501X')->assertSee(route('fatture.xml', $fattura), false);
        $this->get(route('fatture.xml', $fattura))->assertOk();
        $this->assertStringContainsString('NREDAA80A41H501Z', $this->get(route('compensi-istruttori.export', ['anno' => 2027]))->assertOk()->streamedContent());
    }

    public function test_con_un_altra_carica_valgono_i_permessi_di_tutte(): void
    {
        $this->revisore->syncRoles(['revisore', 'segretario']);
        $this->come($this->revisore);
        $this->get(route('soci.show', $this->socia))->assertOk();
        $this->come($this->admin);
        $this->get(route('ruoli.index'))->assertOk()->assertSee('valgono i permessi di tutte')->assertSee('Accesso fino al');
    }

    public function test_un_token_non_apre_quello_che_il_revisore_non_vede(): void
    {
        $this->post(route('api-tokens.store'), ['nome' => 'Tutto', 'abilities' => ['*']])->assertSessionHasNoErrors();
        $token = session('nuovo_token');
        $this->assertNotEmpty($token);
        $this->app['auth']->forgetGuards();
        foreach (['soci', 'quote', 'tessere'] as $modulo) {
            $this->getJson('/api/v1/'.$modulo, ['Authorization' => 'Bearer '.$token])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        }
    }

    public function test_la_data_di_fine_chiude_sessioni_login_token_e_calendario(): void
    {
        $this->revisore->update(['accesso_fino_al' => '2027-04-10']);
        $this->post(route('calendario-personale.genera'))->assertSessionHasNoErrors();
        $feed = '/calendario/'.session('calendario_token').'.ics';
        $token = $this->revisore->createToken('prova', ['health:read', 'soci:read'])->plainTextToken;
        // Il giorno stesso si entra ancora, fino a mezzanotte in Italia
        $this->travelTo('2027-04-10 21:59:00');
        $this->come($this->revisore);
        $this->get(route('prima-nota.index'))->assertOk();
        $this->get($feed)->assertOk();

        $this->travelTo('2027-04-10 22:01:00');
        $this->come($this->revisore);
        $this->get(route('prima-nota.index'))->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->post(route('login'), ['email' => $this->revisore->email, 'password' => 'Password-di-prova-1'])->assertSessionHasErrors('email');
        $this->assertGuest('web');
        $this->getJson('/api/v1/soci', ['Authorization' => 'Bearer '.$token])->assertForbidden()->assertJsonPath('code', 'key_disabled');
        $this->app['auth']->forgetGuards();
        $this->get($feed)->assertNotFound();

        // Spostata la data, si rientra
        $this->revisore->fresh()->update(['accesso_fino_al' => '2027-05-01']);
        $this->post(route('login'), ['email' => $this->revisore->email, 'password' => 'Password-di-prova-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticated('web');
    }

    public function test_un_amministratore_non_resta_mai_fuori_e_la_data_vale_per_quella_associazione(): void
    {
        $this->admin->update(['accesso_fino_al' => '2020-01-01']);
        $this->assertNull($this->admin->fresh()->accesso_fino_al);
        // Anche se la colonna venisse scritta a mano
        Utente::query()->whereKey($this->admin->id)->toBase()->update(['accesso_fino_al' => '2020-01-01']);
        $this->come($this->admin);
        $this->get(route('dashboard'))->assertOk();
        $this->put(route('ruoli.update', $this->admin), ['ruoli' => ['revisore'], 'accesso_fino_al' => '2027-04-11'])->assertForbidden();

        $this->revisore->update(['accesso_fino_al' => '2027-05-01']);
        $this->revisore->update(['associazione_id' => $this->creaAltra()]);
        $this->assertNull($this->revisore->fresh()->accesso_fino_al);
        $promosso = $this->staff('revisore');
        $promosso->update(['accesso_fino_al' => '2027-05-01']);
        $promosso->update(['ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE]);
        $this->assertNull($promosso->fresh()->accesso_fino_al);
    }

    private function creaAltra(): string
    {
        return Associazione::factory()->create()->id;
    }

    public function test_l_amministratore_sceglie_la_data(): void
    {
        $this->come($this->admin);
        $salva = fn (array $dati) => $this->put(route('ruoli.update', $this->revisore), $dati + ['ruoli' => ['revisore']]);
        $salva(['accesso_fino_al' => '2027-04-09'])->assertSessionHasErrors('accesso_fino_al');
        $salva(['accesso_fino_al' => '2027-06-30'])->assertSessionHasNoErrors();
        $this->assertSame('2027-06-30', $this->revisore->fresh()->accesso_fino_al->toDateString());
        $this->assertDatabaseHas('activity_log', ['subject_id' => $this->revisore->id, 'event' => 'updated']);
        $this->get(route('ruoli.index'))->assertSee('Accesso fino al 30/06/2027');
        // Chi non manda il campo non lo cancella; una data passata si può lasciare
        $salva([])->assertSessionHasNoErrors();
        $this->assertNotNull($this->revisore->fresh()->accesso_fino_al);
        $this->travelTo('2027-07-05 09:00:00');
        $this->come($this->admin);
        $this->get(route('ruoli.index'))->assertSee('Accesso finito il 30/06/2027');
        $salva(['accesso_fino_al' => '2027-06-30'])->assertSessionHasNoErrors();
        $salva(['accesso_fino_al' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->revisore->fresh()->accesso_fino_al);

        $estraneo = Utente::factory()->operatore()->create(['associazione_id' => $this->creaAltra()]);
        $this->put(route('ruoli.update', $estraneo), ['ruoli' => ['revisore'], 'accesso_fino_al' => '2027-12-31'])->assertForbidden();
        $this->come($this->revisore);
        $salva(['accesso_fino_al' => '2030-01-01'])->assertForbidden();
    }

    public function test_avviso_agli_amministratori_una_volta_per_data(): void
    {
        Notification::fake();
        $altroAdmin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->creaAltra()]);
        $lontano = $this->staff('revisore');
        $lontano->update(['accesso_fino_al' => '2027-04-18']);
        $this->revisore->update(['accesso_fino_al' => '2027-04-17']);
        $this->artisan('accessi:avvisa-scadenza')->assertSuccessful();
        $this->artisan('accessi:avvisa-scadenza')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, AccessoInScadenzaNotification::class, 1);
        Notification::assertSentTo($this->admin, AccessoInScadenzaNotification::class, fn ($n): bool => $n->chi === $this->revisore->nome_completo && $n->giorno === '17/04/2027');
        Notification::assertNotSentTo([$altroAdmin, $this->revisore], AccessoInScadenzaNotification::class);

        // Data nuova, avviso nuovo; finito o disattivato, nessun avviso
        $this->revisore->fresh()->update(['accesso_fino_al' => '2027-04-15']);
        $lontano->fresh()->update(['accesso_fino_al' => '2027-04-15', 'attivo' => false]);
        $this->artisan('accessi:avvisa-scadenza')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, AccessoInScadenzaNotification::class, 2);
    }
}
