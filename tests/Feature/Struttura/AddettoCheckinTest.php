<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Support\RuoliAssociazione;
use Database\Seeders\RolesSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ['checkin.view', 'checkin.create', 'manuale.view'],
            RuoliAssociazione::permessi('addetto_checkin'),
        );

        foreach (['operatore', 'presidente', 'vicepresidente', 'segretario', 'responsabile_sede', 'admin_associazione', 'super_admin'] as $ruolo) {
            $this->assertContains('checkin.view', RuoliAssociazione::permessi($ruolo), $ruolo);
            $this->assertContains('checkin.create', RuoliAssociazione::permessi($ruolo), $ruolo);
        }
        $this->assertNotContains('checkin.create', RuoliAssociazione::permessi('volontario'));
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
        $this->comeAddetto()->post(route('eventi.presenze.store', $evento), ['prenotazioni' => []])
            ->assertStatus(302);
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
