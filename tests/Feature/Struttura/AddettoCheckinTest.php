<?php

namespace Tests\Feature\Struttura;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\PresenzaSede;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Support\OraItaliana;
use App\Support\RuoliAssociazione;
use Database\Seeders\RolesSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Issue #74: ruolo "Addetto check-in" con i permessi speciali checkin.view e
 * checkin.create. Lavora su scanner, kiosk, presenze e appello senza vedere
 * anagrafica, quote, tessere ed export.
 */
class AddettoCheckinTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $addetto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->addetto->syncRoles(['addetto_checkin']);
    }

    private function comeAddetto(): self
    {
        return $this->actingAs($this->addetto)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function socioConTessera(array $attributi = []): Socio
    {
        $socio = Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
        ], $attributi));
        Tessera::factory()->create(['socio_id' => $socio->id]);

        return $socio;
    }

    public function test_il_ruolo_ha_solo_i_permessi_del_check_in(): void
    {
        $this->assertArrayHasKey('addetto_checkin', RuoliAssociazione::RUOLI_STAFF);
        $this->assertSame('Addetto check-in', RuoliAssociazione::label('addetto_checkin'));
        $this->assertEqualsCanonicalizing(
            ['checkin.view', 'checkin.create', 'manuale.view', 'presenze.create', 'attivita.gestire'],
            RuoliAssociazione::permessi('addetto_checkin'),
        );

        foreach (['presidente', 'vicepresidente', 'segretario', 'admin_associazione', 'super_admin'] as $ruolo) {
            $this->assertContains('checkin.view', RuoliAssociazione::permessi($ruolo), $ruolo);
            $this->assertContains('checkin.create', RuoliAssociazione::permessi($ruolo), $ruolo);
        }
        // Operatore e responsabile di sede fanno il check-in degli eventi con
        // eventi.update / tessere.view; checkin.* aprirebbe l'appello delle assemblee
        foreach (['operatore', 'responsabile_sede', 'volontario'] as $ruolo) {
            $this->assertNotContains('checkin.view', RuoliAssociazione::permessi($ruolo), $ruolo);
            $this->assertNotContains('checkin.create', RuoliAssociazione::permessi($ruolo), $ruolo);
        }
    }

    public function test_scanner_kiosk_e_check_in_consentiti(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa di fine anno']);
        $socio = $this->socioConTessera(['email' => 'riservata@example.test', 'codice_fiscale' => 'RSSMRA80A01H501U']);
        $tessera = Tessera::query()->where('socio_id', $socio->id)->firstOrFail();

        $this->comeAddetto()->get('/tessere/checkin')->assertOk()->assertSee('Festa di fine anno');
        $this->comeAddetto()->get(route('checkin-kiosk.show', $evento))->assertOk();
        $this->comeAddetto()->getJson(route('checkin-kiosk.contatore', $evento))->assertOk()->assertJson(['presenze' => 0]);

        $risposta = $this->comeAddetto()->postJson('/tessere/checkin', [
            'evento_id' => $evento->id,
            'numero_tessera' => $tessera->numero_tessera,
        ])->assertOk()->assertJson([
            'success' => true,
            'socio' => ['nome' => $socio->nome, 'cognome' => $socio->cognome],
        ]);

        // Solo nome, cognome e numero: niente dati di anagrafica
        $this->assertStringNotContainsString('riservata@example.test', (string) $risposta->getContent());
        $this->assertStringNotContainsString('RSSMRA80A01H501U', (string) $risposta->getContent());

        $this->assertDatabaseHas('eventi_partecipanti', [
            'evento_id' => $evento->id,
            'socio_id' => $socio->id,
            'stato_partecipazione' => 'Confermato',
        ]);

        $this->comeAddetto()->get(route('eventi.presenze.index', $evento))->assertOk();

        // Prenotazione valida: una lista vuota fallirebbe la validazione
        // (302) prima dell'autorizzazione e non proverebbe nulla
        $prenotazione = Prenotazione::factory()->confermata()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
        ]);
        $this->comeAddetto()->post(route('eventi.presenze.store', $evento), ['prenotazioni' => [$prenotazione->id]])
            ->assertRedirect(route('eventi.presenze.index', $evento))
            ->assertSessionHas('success', 'Presenze registrate: 1.');
        $this->assertNotNull($prenotazione->fresh()->checkin_at);
        $this->assertSame($this->addetto->id, $prenotazione->fresh()->checkin_utente_id);
    }

    public function test_la_pagina_presenze_non_mostra_l_email_all_addetto(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $account = Account::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Giulia',
            'cognome' => 'Prenotante',
            'email' => 'giulia.prenotante@example.test',
        ]);
        Prenotazione::factory()->confermata()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'account_id' => $account->id,
        ]);

        $this->comeAddetto()->get(route('eventi.presenze.index', $evento))
            ->assertOk()
            ->assertSee('Prenotante')
            ->assertDontSee('giulia.prenotante@example.test');

        // Chi vede gli eventi continua a vedere l'email dell'account
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('eventi.presenze.index', $evento))
            ->assertOk()
            ->assertSee('giulia.prenotante@example.test');
    }

    public function test_presenze_in_blocco_vietate_senza_permessi_di_registrazione(): void
    {
        // Il volontario vede gli eventi in sola lettura: niente eventi.update né checkin.create
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $prenotazione = Prenotazione::factory()->confermata()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
        ]);

        $this->actingAs($volontario)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('eventi.presenze.store', $evento), ['prenotazioni' => [$prenotazione->id]])
            ->assertForbidden();
        $this->assertNull($prenotazione->fresh()->checkin_at);
    }

    public function test_anagrafica_quote_tessere_ed_export_vietati(): void
    {
        $socio = $this->socioConTessera();

        $this->comeAddetto()->get(route('soci.show', $socio))->assertForbidden();
        $this->comeAddetto()->get('/soci/export')->assertForbidden();
        $this->comeAddetto()->get('/quote')->assertForbidden();
        $this->comeAddetto()->get('/quote/export')->assertForbidden();
        $this->comeAddetto()->get('/tessere')->assertForbidden();
        $this->comeAddetto()->get('/tessere/export')->assertForbidden();
        $this->comeAddetto()->get(route('eventi.index'))->assertForbidden();
    }

    public function test_sidebar_mostra_la_voce_check_in(): void
    {
        $this->comeAddetto()->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('tessere.checkin'), false)
            ->assertDontSee(route('soci.index'), false);
    }

    public function test_appello_dell_assemblea(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addDay(),
        ]);
        $socio = $this->socioConTessera(['numero_socio' => 'AP-1']);
        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $riunione->id,
            'socio_id' => $socio->id,
            'carica_ruolo' => null,
            'stato' => RiunionePartecipante::STATO_INVITATO,
        ]);

        // L'assemblea è raggiungibile dalla pagina del check-in
        $this->comeAddetto()->get('/tessere/checkin')->assertOk()->assertSee(route('riunioni.appello', $riunione), false);

        $this->comeAddetto()->get(route('riunioni.appello', $riunione))->assertOk();
        $this->comeAddetto()->post(route('riunioni.appello.codice', $riunione), ['codice' => 'AP-1'])
            ->assertRedirect(route('riunioni.appello', $riunione))
            ->assertSessionHas('success');

        $this->assertTrue(RiunionePartecipante::query()->where('socio_id', $socio->id)->firstOrFail()->isPresente());

        // La gestione della riunione resta riservata
        $this->comeAddetto()->get(route('riunioni.show', $riunione))->assertForbidden();
    }

    /**
     * Ricerca per nome dell'appello: l'addetto trova solo gli aventi diritto
     * attivi, senza stato né contatto, come al kiosk e al check-in eventi.
     * Chi vede i soci continua a trovare anche i non attivi con lo stato.
     */
    public function test_la_ricerca_dell_appello_non_rivela_stato_e_contatti_all_addetto(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addDay(),
        ]);
        $attivo = $this->socioConTessera(['cognome' => 'Zanardelli', 'nome' => 'Anna', 'email' => 'anna.zan@example.org']);
        $radiato = $this->socioConTessera(['cognome' => 'Zanardelli', 'nome' => 'Bruno', 'stato' => Socio::STATO_RADIATO]);
        foreach ([$attivo, $radiato] as $socio) {
            RiunionePartecipante::factory()->create([
                'associazione_id' => $this->associazione->id,
                'riunione_id' => $riunione->id,
                'socio_id' => $socio->id,
                'carica_ruolo' => null,
                'stato' => RiunionePartecipante::STATO_INVITATO,
            ]);
        }

        $risposta = $this->comeAddetto()
            ->getJson(route('riunioni.appello.cerca', [$riunione, 'q' => 'Zanardelli']))
            ->assertOk();
        $this->assertSame([$attivo->id], array_column($risposta->json('risultati'), 'id'));
        $this->assertArrayNotHasKey('stato', $risposta->json('risultati.0'));
        $this->assertArrayNotHasKey('contatto', $risposta->json('risultati.0'));
        $this->assertStringNotContainsString('example.org', (string) $risposta->getContent());

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->syncRoles(['admin_associazione']);
        $risultati = $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->getJson(route('riunioni.appello.cerca', [$riunione, 'q' => 'Zanardelli']))
            ->assertOk()
            ->json('risultati');
        $this->assertEqualsCanonicalizing([$attivo->id, $radiato->id], array_column($risultati, 'id'));
        $this->assertContains(Socio::STATO_RADIATO, array_column($risultati, 'stato'));
    }

    /**
     * L'appello carica gli aventi diritto di tutta l'associazione: chi non ha
     * il modulo riunioni (operatore, responsabile di sede) e l'addetto
     * limitato a una sede non lo aprono e non registrano presenze.
     */
    public function test_appello_vietato_a_chi_non_ha_le_riunioni_o_e_limitato_per_sede(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addDay(),
        ]);
        $socio = $this->socioConTessera(['numero_socio' => 'AP-2', 'cognome' => 'Fuorisede']);
        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $riunione->id,
            'socio_id' => $socio->id,
            'carica_ruolo' => null,
            'stato' => RiunionePartecipante::STATO_INVITATO,
        ]);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->assegnaSedi([$padova->id]);
        $this->addetto->assegnaSedi([$padova->id]);

        foreach (['operatore' => $operatore, 'responsabile_sede' => $responsabile, 'addetto limitato' => $this->addetto] as $chi => $utente) {
            $sessione = $this->actingAs($utente->fresh())->withSession(['associazione_id' => $this->associazione->id]);

            $sessione->get(route('riunioni.appello', $riunione))->assertForbidden();
            $sessione->post(route('riunioni.appello.codice', $riunione), ['codice' => 'AP-2'])->assertForbidden();
            $sessione->get('/tessere/checkin')->assertOk()->assertDontSee(route('riunioni.appello', $riunione), false);
            $this->assertFalse(RiunionePartecipante::query()->where('socio_id', $socio->id)->firstOrFail()->isPresente(), $chi);
        }
    }

    /**
     * I permessi del check-in valgono solo per l'appello delle assemblee: le
     * presenze di una riunione del direttivo richiedono riunioni.update.
     */
    public function test_presenze_del_direttivo_vietate_con_i_soli_permessi_del_check_in(): void
    {
        $direttivo = Riunione::factory()->create([
            'associazione_id' => $this->associazione->id,
            'organo' => Riunione::ORGANO_DIRETTIVO,
            'data_ora' => now()->addDay(),
        ]);
        $socio = $this->socioConTessera(['numero_socio' => 'DIR-1']);
        $partecipante = RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $direttivo->id,
            'socio_id' => $socio->id,
            'stato' => RiunionePartecipante::STATO_INVITATO,
        ]);

        $this->comeAddetto()
            ->put(route('riunioni.partecipanti.presenza', [$direttivo, $partecipante]), ['stato' => RiunionePartecipante::STATO_CONFERMATO])
            ->assertForbidden();
        $this->assertSame(RiunionePartecipante::STATO_INVITATO, $partecipante->fresh()->stato);

        $this->comeAddetto()->get(route('riunioni.appello', $direttivo))->assertForbidden();

        // Sull'assemblea la presenza a un clic resta consentita
        $assemblea = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addDay(),
        ]);
        $inAssemblea = RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $assemblea->id,
            'socio_id' => $socio->id,
            'carica_ruolo' => null,
            'stato' => RiunionePartecipante::STATO_INVITATO,
        ]);
        $this->comeAddetto()
            ->put(route('riunioni.partecipanti.presenza', [$assemblea, $inAssemblea]), ['stato' => RiunionePartecipante::STATO_CONFERMATO, 'ritorno' => 'appello'])
            ->assertRedirect(route('riunioni.appello', $assemblea));
        $this->assertTrue($inAssemblea->fresh()->isPresente());
    }

    public function test_gli_eventi_selezionabili_rispettano_le_sedi(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $this->addetto->assegnaSedi([$padova->id]);

        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $padova->id, 'titolo' => 'Evento Padova']);
        $fuori = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $vicenza->id, 'titolo' => 'Evento Vicenza']);

        $this->comeAddetto()->get('/tessere/checkin')
            ->assertOk()
            ->assertSee('Evento Padova')
            ->assertDontSee('Evento Vicenza');

        $this->comeAddetto()->get(route('checkin-kiosk.show', $fuori))->assertNotFound();
    }

    /**
     * checkin.create non scavalca il perimetro di sede: l'addetto (o qualsiasi
     * ruolo con checkin.create) limitato a Padova non registra presenze in
     * blocco sugli eventi di tutta l'associazione o di un'altra sede.
     */
    public function test_presenze_in_blocco_nel_perimetro_di_sede(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $this->addetto->assegnaSedi([$padova->id]);

        $diTutti = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => null]);
        $diPadova = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $padova->id]);
        $fuori = Prenotazione::factory()->confermata()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $diTutti->id]);
        $dentro = Prenotazione::factory()->confermata()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $diPadova->id]);

        $this->comeAddetto()->post(route('eventi.presenze.store', $diTutti), ['prenotazioni' => [$fuori->id]])
            ->assertForbidden();
        $this->assertNull($fuori->fresh()->checkin_at);

        $this->comeAddetto()->post(route('eventi.presenze.store', $diPadova), ['prenotazioni' => [$dentro->id]])
            ->assertRedirect(route('eventi.presenze.index', $diPadova));
        $this->assertNotNull($dentro->fresh()->checkin_at);
    }

    /**
     * Il check-in con il numero tessera è un oracolo sui numeri validi: le
     * richieste sono limitate come la lettura dei codici dell'appello.
     */
    public function test_check_in_con_tessera_limitato_nel_numero_di_richieste(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        for ($i = 1; $i <= 120; $i++) {
            $this->comeAddetto()->postJson(route('tessere.checkin.store'), [
                'evento_id' => $evento->id,
                'numero_tessera' => 'INESISTENTE-'.$i,
            ])->assertNotFound();
        }

        $this->comeAddetto()->postJson(route('tessere.checkin.store'), [
            'evento_id' => $evento->id,
            'numero_tessera' => 'INESISTENTE-121',
        ])->assertStatus(429);
    }

    /**
     * L'addetto non vede l'anagrafica: il rifiuto non dice se il socio è
     * sospeso, dimesso o con la tessera scaduta. Chi vede i soci continua a
     * ricevere il motivo preciso.
     */
    public function test_il_rifiuto_del_check_in_non_rivela_lo_stato_del_socio_all_addetto(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $sospeso = $this->socioConTessera(['stato' => Socio::STATO_SOSPESO, 'numero_socio' => 'SOS-1']);
        $scaduto = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'numero_socio' => 'SCA-1',
        ]);
        Tessera::factory()->create(['socio_id' => $scaduto->id, 'stato' => Tessera::STATO_SCADUTA, 'data_scadenza' => OraItaliana::giorno()->subYear()->toDateString()]);

        $rispostaSospeso = $this->comeAddetto()->postJson(route('tessere.checkin.store'), [
            'evento_id' => $evento->id,
            'numero_socio' => 'SOS-1',
        ])->assertStatus(400)->assertJson(['success' => false, 'code' => 'checkin_non_consentito']);
        $rispostaScaduto = $this->comeAddetto()->postJson(route('tessere.checkin.store'), [
            'evento_id' => $evento->id,
            'numero_socio' => 'SCA-1',
        ])->assertStatus(400)->assertJson(['success' => false, 'code' => 'checkin_non_consentito']);

        $this->assertSame($rispostaSospeso->json('error'), $rispostaScaduto->json('error'));
        $this->assertStringNotContainsString(Socio::STATO_SOSPESO, (string) $rispostaSospeso->getContent());
        $this->assertStringNotContainsString('scadut', (string) $rispostaScaduto->getContent());

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'numero_socio' => 'SOS-1'])
            ->assertStatus(400)
            ->assertJson(['code' => 'socio_not_active']);
    }

    /**
     * Stesso rifiuto generico per il check-in da file del lettore (#66):
     * il riepilogo non dice all'addetto perché il socio è stato rifiutato.
     */
    public function test_il_check_in_da_file_non_rivela_lo_stato_del_socio_all_addetto(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->socioConTessera(['stato' => Socio::STATO_SOSPESO, 'numero_socio' => 'SOS-2']);

        $this->comeAddetto()->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->createWithContent('letture.txt', "SOS-2\n"),
        ])->assertRedirect(route('tessere.checkin'));

        $esito = session('esito_file');
        $this->assertSame(1, $esito['conteggi']['non_valido']);
        $this->assertSame('Check-in non consentito per questo socio: rivolgiti alla segreteria.', $esito['errori'][0]['messaggio']);
    }

    /**
     * Ricerca per nome (#50) dell'addetto: solo soci attivi e niente ricerca
     * per email o telefono, che l'addetto non vede.
     */
    public function test_la_ricerca_per_nome_dell_addetto_propone_solo_soci_attivi_e_non_cerca_i_contatti(): void
    {
        $this->socioConTessera(['cognome' => 'Ferraresi', 'nome' => 'Anna', 'email' => 'anna@example.com']);
        $this->socioConTessera(['cognome' => 'Ferraresi', 'nome' => 'Bruno', 'stato' => Socio::STATO_SOSPESO]);

        $risultati = $this->comeAddetto()->getJson(route('tessere.checkin.cerca', ['q' => 'Ferraresi']))
            ->assertOk()
            ->json('risultati');
        $this->assertSame(['Anna Ferraresi'], array_column($risultati, 'nome'));

        $this->comeAddetto()->getJson(route('tessere.checkin.cerca', ['q' => 'anna@example']))
            ->assertOk()
            ->assertJson(['risultati' => []]);
    }

    /**
     * Il kiosk delle presenze in sede rifiuta con lo stesso messaggio generico
     * dello scanner: all'addetto non dice se il socio è radiato o con la
     * tessera scaduta. Chi vede i soci riceve il motivo preciso.
     */
    public function test_il_rifiuto_del_kiosk_presenze_non_rivela_lo_stato_del_socio_all_addetto(): void
    {
        Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede unica']);
        $radiato = $this->socioConTessera(['stato' => Socio::STATO_RADIATO, 'numero_socio' => 'RAD-1']);
        $scaduto = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'numero_socio' => 'SCA-2',
        ]);
        Tessera::factory()->create(['socio_id' => $scaduto->id, 'stato' => Tessera::STATO_SCADUTA, 'data_scadenza' => OraItaliana::giorno()->subYear()->toDateString()]);

        $rispostaRadiato = $this->comeAddetto()->postJson(route('presenze-sede.store'), ['metodo' => 'nome', 'socio_id' => $radiato->id])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'code' => 'checkin_non_consentito']);
        $rispostaScaduto = $this->comeAddetto()->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'numero_socio' => 'SCA-2'])
            ->assertStatus(400)
            ->assertJson(['success' => false, 'code' => 'checkin_non_consentito']);

        $this->assertSame($rispostaRadiato->json('error'), $rispostaScaduto->json('error'));
        $this->assertStringNotContainsString(Socio::STATO_RADIATO, (string) $rispostaRadiato->getContent());
        $this->assertStringNotContainsString('scadut', (string) $rispostaScaduto->getContent());
        $this->assertDatabaseCount('presenze_sede', 0);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson(route('presenze-sede.store'), ['metodo' => 'nome', 'socio_id' => $radiato->id])
            ->assertStatus(400)
            ->assertJson(['code' => 'socio_not_active']);
    }

    public function test_kiosk_delle_presenze_in_sede_senza_contatti_ne_riepilogo(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede unica']);
        $socio = $this->socioConTessera([
            'cognome' => 'Pellizzari', 'nome' => 'Dora', 'email' => 'dora.segreta@example.org', 'telefono' => '3471234567',
        ]);
        $this->socioConTessera(['cognome' => 'Pellizzari', 'nome' => 'Ugo', 'stato' => Socio::STATO_SOSPESO]);

        $this->comeAddetto()->get(route('presenze-sede.kiosk'))->assertOk();
        $this->comeAddetto()->get(route('dashboard'))->assertSee(route('presenze-sede.kiosk'), false);

        // Ricerca per nome: solo soci attivi, niente email né telefono
        $cerca = fn (string $q) => $this->comeAddetto()
            ->getJson(route('presenze-sede.cerca', ['q' => $q]))->assertOk();
        $risposta = $cerca('pelliz');
        $this->assertSame([$socio->id], array_column($risposta->json('risultati'), 'id'));
        $this->assertStringNotContainsString('dora.segreta@example.org', (string) $risposta->getContent());
        $this->assertStringNotContainsString('3471234567', (string) $risposta->getContent());
        $this->assertSame([], $cerca('dora.segreta@example.org')->json('risultati'));
        $this->assertSame([], $cerca('3471234567')->json('risultati'));

        $this->comeAddetto()->postJson(route('presenze-sede.store'), ['metodo' => 'nome', 'socio_id' => $socio->id])
            ->assertOk()
            ->assertJson(['success' => true, 'duplicata' => false]);
        $this->assertDatabaseHas('presenze_sede', [
            'socio_id' => $socio->id,
            'sede_id' => $sede->id,
            'metodo' => 'nome',
        ]);

        // Riepilogo e cancellazioni restano fuori
        $this->comeAddetto()->get(route('presenze-sede.index'))->assertForbidden();
        $presenza = PresenzaSede::query()->where('socio_id', $socio->id)->sole();
        $this->comeAddetto()->deleteJson(route('presenze-sede.destroy', $presenza))->assertForbidden();
    }

    public function test_aggiorna_permessi_porta_il_kiosk_agli_addetti_esistenti(): void
    {
        // Installazione precedente: il ruolo senza presenze.create
        Role::findByName('addetto_checkin', 'web')->revokePermissionTo('presenze.create');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($this->addetto->fresh()->can('create', PresenzaSede::class));

        $this->artisan('app:aggiorna-permessi')->assertSuccessful();

        $this->assertTrue($this->addetto->fresh()->can('create', PresenzaSede::class));
        $this->assertFalse($this->addetto->fresh()->can('viewAny', PresenzaSede::class));
    }

    public function test_il_login_non_riaggiunge_operatore(): void
    {
        event(new Login('web', $this->addetto, false));

        $this->assertEqualsCanonicalizing(['addetto_checkin'], $this->addetto->fresh()->getRoleNames()->all());
    }

    public function test_senza_permessi_del_check_in_lo_scanner_e_vietato(): void
    {
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);

        $this->actingAs($volontario)->withSession(['associazione_id' => $this->associazione->id])
            ->get('/tessere/checkin')->assertForbidden();
    }
}
