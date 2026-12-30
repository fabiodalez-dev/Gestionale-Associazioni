<?php

namespace Tests\Feature\Struttura;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Sede;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Services\Struttura\CloneAssociazioneConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class AssociazioniTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_vede_l_elenco_associazioni(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $associazione = Associazione::factory()->create(['nome' => 'Polisportiva Test']);

        $response = $this->actingAs($superAdmin)->get('/associazioni');

        $response->assertOk();
        $response->assertSee('Polisportiva Test');
    }

    public function test_admin_associazione_non_accede_alle_associazioni(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create();

        $this->actingAs($admin)->get('/associazioni')->assertForbidden();
        $this->actingAs($admin)->post('/associazioni', ['nome' => 'X', 'email' => 'x@x.it'])->assertForbidden();
    }

    public function test_creazione_associazione_con_sede_e_admin(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();

        $response = $this->actingAs($superAdmin)->post('/associazioni', [
            'nome' => 'Nuova Associazione',
            'email' => 'nuova@example.com',
            'provincia' => 'MI',
            'cap' => '20100',
            'tipo_scadenza_default' => 'annuale',
            'giorni_notifica_scadenza' => 15,
            'attiva' => '1',
            'create_sede' => '1',
            'sede_nome' => '',
            'create_admin' => '1',
            'admin_nome' => 'Mario',
            'admin_cognome' => 'Bianchi',
            'admin_email' => 'mario.bianchi@example.com',
            'admin_password' => 'Lampione-Viola-Treno-42',
        ]);

        $response->assertRedirect(route('associazioni.index'));
        $response->assertSessionHas('success');

        $associazione = Associazione::where('email', 'nuova@example.com')->first();
        $this->assertNotNull($associazione);
        $this->assertSame('annuale', $associazione->tipo_scadenza_default);

        // Sede iniziale con nome di default
        $this->assertDatabaseHas('sedi', [
            'associazione_id' => $associazione->id,
            'nome' => 'Sede Principale',
        ]);

        // Admin contestuale collegato e con ruolo forzato
        $this->assertDatabaseHas('utenti', [
            'email' => 'mario.bianchi@example.com',
            'associazione_id' => $associazione->id,
            'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE,
        ]);
    }

    public function test_email_duplicata_blocca_la_creazione(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        Associazione::factory()->create(['email' => 'doppia@example.com']);

        $response = $this->actingAs($superAdmin)->post('/associazioni', [
            'nome' => 'Doppione',
            'email' => 'doppia@example.com',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertSame(1, Associazione::where('email', 'doppia@example.com')->count());
    }

    public function test_clonazione_configurazioni_rimappa_i_template_tessera(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();

        $sorgente = Associazione::factory()->create();
        $tipo = TipoSocio::create([
            'associazione_id' => $sorgente->id,
            'nome' => 'Ordinario',
            'descrizione' => 'Tipo base',
        ]);
        TesseraTemplate::create([
            'associazione_id' => $sorgente->id,
            'tipo_socio_id' => $tipo->id,
            'titolo' => 'Template Tessera',
            'contenuto' => 'Tessera {NUMERO_TESSERA}',
            'attivo' => true,
        ]);
        Sede::create(['associazione_id' => $sorgente->id, 'nome' => 'Sede Clonabile']);

        $response = $this->actingAs($superAdmin)->post('/associazioni', [
            'nome' => 'Destinazione',
            'email' => 'destinazione@example.com',
            'clone_enable' => '1',
            'clone_from_assoc_id' => $sorgente->id,
            'clone_tipi' => '1',
            'clone_sedi' => '1',
            'clone_templates' => '1',
        ]);

        $response->assertSessionHasNoErrors();

        $destinazione = Associazione::where('email', 'destinazione@example.com')->firstOrFail();

        $tipoClonato = TipoSocio::query()->forAssociazione($destinazione->id)->where('nome', 'Ordinario')->first();
        $this->assertNotNull($tipoClonato);
        $this->assertNotSame($tipo->id, $tipoClonato->id);

        // Il template clonato punta al NUOVO tipo (rimappato)
        $templateClonato = TesseraTemplate::query()->forAssociazione($destinazione->id)->first();
        $this->assertNotNull($templateClonato);
        $this->assertSame($tipoClonato->id, $templateClonato->tipo_socio_id);

        $this->assertDatabaseHas('sedi', ['associazione_id' => $destinazione->id, 'nome' => 'Sede Clonabile']);
    }

    public function test_eliminazione_richiede_conferma_del_nome(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $associazione = Associazione::factory()->create(['nome' => 'Da Eliminare']);

        // Nome sbagliato → nessuna eliminazione
        $this->actingAs($superAdmin)
            ->delete('/associazioni/'.$associazione->id, ['conferma_nome' => 'Sbagliato'])
            ->assertSessionHasErrors('conferma_nome');
        $this->assertDatabaseHas('associazioni', ['id' => $associazione->id]);

        // Nome corretto → eliminata, utenti scollegati
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);

        $this->actingAs($superAdmin)
            ->delete('/associazioni/'.$associazione->id, ['conferma_nome' => 'Da Eliminare'])
            ->assertRedirect(route('associazioni.index'));

        $this->assertDatabaseMissing('associazioni', ['id' => $associazione->id]);
        $this->assertNull($admin->fresh()->associazione_id);
    }

    public function test_rimozione_admin_scollega_senza_cambiare_ruolo(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $associazione = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);

        $this->actingAs($superAdmin)
            ->post('/associazioni/'.$associazione->id.'/rimuovi-admin', ['utente_id' => $admin->id])
            ->assertRedirect();

        $admin->refresh();
        $this->assertNull($admin->associazione_id);
        $this->assertSame(Utente::RUOLO_ADMIN_ASSOCIAZIONE, $admin->ruolo);
        $this->assertFalse($admin->attivo, 'senza associazione l\'utente resta disattivato');
        $this->assertNull($admin->remember_token);
    }

    public function test_eliminazione_cancella_le_chiavi_api_e_revoca_i_token_degli_utenti(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $associazione = Associazione::factory()->create(['nome' => 'Tenant Con Chiavi']);
        $altra = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->createToken('script', ['soci:read']);
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->createToken('script', ['soci:read']);
        $chiaveTenant = ApiKey::create([
            'associazione_id' => $associazione->id, 'api_key' => ApiKey::generaChiave(),
            'nome' => 'Tenant', 'permessi' => ['*'], 'attiva' => true,
        ]);
        $chiaveAltra = ApiKey::create([
            'associazione_id' => $altra->id, 'api_key' => ApiKey::generaChiave(),
            'nome' => 'Altra', 'permessi' => ['*'], 'attiva' => true,
        ]);

        $this->actingAs($superAdmin)
            ->delete('/associazioni/'.$associazione->id, ['conferma_nome' => 'Tenant Con Chiavi'])
            ->assertRedirect(route('associazioni.index'));

        // Nessuna chiave del tenant sopravvive (né come orfana né come globale)
        $this->assertNull(ApiKey::find($chiaveTenant->id));
        $this->assertSame(0, ApiKey::query()->whereNull('associazione_id')->count());
        $this->assertNotNull(ApiKey::find($chiaveAltra->id));

        $this->assertSame(0, $admin->tokens()->count());
        $this->assertFalse($admin->fresh()->attivo);
        $this->assertSame(1, $estraneo->tokens()->count());
    }

    public function test_rimozione_admin_revoca_i_suoi_token_sanctum(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $associazione = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->createToken('script', ['soci:read']);
        $collega = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $collega->createToken('script', ['soci:read']);

        $this->actingAs($superAdmin)
            ->post('/associazioni/'.$associazione->id.'/rimuovi-admin', ['utente_id' => $admin->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(0, $admin->tokens()->count());
        $this->assertSame(1, $collega->tokens()->count());
    }

    public function test_ricollegare_un_admin_disattivato_non_lo_riattiva_ma_avvisa(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $associazione = Associazione::factory()->create(['nome' => 'Destinazione', 'email' => 'dest@example.com']);
        $scollegato = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => null,
            'attivo' => false,
            'nome' => 'Rientro',
            'cognome' => 'Admin',
        ]);

        $this->actingAs($superAdmin)
            ->put('/associazioni/'.$associazione->id, [
                'nome' => 'Destinazione',
                'email' => 'dest@example.com',
                'attiva' => '1',
                'link_admin_user_id' => $scollegato->id,
            ])
            ->assertRedirect(route('associazioni.index'))
            ->assertSessionHas('warning', fn ($w) => str_contains((string) $w, 'Rientro Admin') && str_contains((string) $w, 'disattivato'));

        $scollegato->refresh();
        $this->assertSame($associazione->id, $scollegato->associazione_id);
        // Riattivazione solo consapevole, dalla pagina Amministratori
        $this->assertFalse($scollegato->attivo);
    }

    public function test_ricerca_utenti_solo_super_admin_ed_esclude_super_admin(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create(['nome' => 'Capo', 'cognome' => 'Supremo']);
        $libero = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => null,
            'nome' => 'Disponibile',
            'cognome' => 'Libero',
        ]);
        Utente::factory()->adminAssociazione()->create(['nome' => 'Occupato', 'cognome' => 'Collegato']);

        // admin_associazione → 403
        $this->actingAs(Utente::factory()->adminAssociazione()->create())
            ->get('/api/utenti-search?q=Disponibile')
            ->assertForbidden();

        $response = $this->actingAs($superAdmin)->get('/api/utenti-search?available=1&q=ile');

        $response->assertOk();
        $items = $response->json('items');
        $ids = array_column($items, 'id');

        $this->assertContains($libero->id, $ids);
        // Nessun super_admin nei risultati e nessun utente già collegato
        foreach ($items as $item) {
            $this->assertNotSame(Utente::RUOLO_SUPER_ADMIN, $item['ruolo']);
            $this->assertNull($item['associazione_id']);
        }
    }

    public function test_eliminare_l_associazione_del_super_admin_non_lo_disattiva(): void
    {
        // Come dopo il wizard: il super admin è collegato alla prima associazione
        $prima = Associazione::factory()->create(['nome' => 'Prima Associazione']);
        $seconda = Associazione::factory()->create(['nome' => 'Seconda Associazione', 'attiva' => true]);
        $superAdmin = Utente::factory()->superAdmin()->create(['associazione_id' => $prima->id]);
        $superAdmin->createToken('script', ['soci:read']);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $prima->id]);

        $this->actingAs($superAdmin)
            ->withSession(['associazione_id' => $prima->id, 'associazione_nome' => $prima->nome])
            ->delete('/associazioni/'.$prima->id, ['conferma_nome' => 'Prima Associazione'])
            ->assertRedirect(route('associazioni.index'))
            ->assertSessionMissing('associazione_id');

        $superAdmin->refresh();
        $this->assertTrue($superAdmin->attivo);
        $this->assertNull($superAdmin->associazione_id);
        $this->assertSame(0, $superAdmin->tokens()->count(), 'il token valeva solo per la prima: scollegato diventerebbe globale');
        $this->assertFalse($admin->fresh()->attivo, 'gli altri utenti restano disattivati');

        // Continua a lavorare sulla seconda associazione
        $this->get('/associazioni')->assertOk();
        $this->post('/tenant/switch', ['associazione_id' => $seconda->id])->assertSessionHas('associazione_id', $seconda->id);
        $this->get('/soci')->assertOk();
    }

    public function test_rimuovere_un_super_admin_dall_associazione_lo_scollega_senza_disattivarlo(): void
    {
        $associazione = Associazione::factory()->create();
        $superAdmin = Utente::factory()->superAdmin()->create(['associazione_id' => $associazione->id]);
        $superAdmin->createToken('script', ['soci:read']);

        $this->actingAs($superAdmin)
            ->post('/associazioni/'.$associazione->id.'/rimuovi-admin', ['utente_id' => $superAdmin->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $superAdmin->refresh();
        $this->assertNull($superAdmin->associazione_id);
        $this->assertTrue($superAdmin->attivo);
        $this->assertSame(0, $superAdmin->tokens()->count());
    }

    public function test_super_admin_con_un_associazione_eliminata_in_sessione_torna_alla_vista_globale(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $eliminata = Associazione::factory()->create();
        $id = $eliminata->id;
        $eliminata->delete();

        $this->actingAs($superAdmin)
            ->withSession(['associazione_id' => $id, 'associazione_nome' => 'Eliminata'])
            ->get('/soci')
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('associazione_id');
    }

    public function test_se_la_creazione_si_rompe_non_resta_nulla_a_meta(): void
    {
        $sorgente = Associazione::factory()->create();
        $this->mock(CloneAssociazioneConfigService::class, fn (MockInterface $m) => $m->shouldReceive('clone')->once()->andThrow(new RuntimeException('Guasto')));
        $this->actingAs(Utente::factory()->superAdmin()->create())->from('/associazioni')->post('/associazioni', ['nome' => 'Rotta', 'email' => 'rotta@example.com', 'clone_enable' => '1', 'clone_from_assoc_id' => $sorgente->id, 'clone_sedi' => '1'])
            ->assertRedirect('/associazioni')->assertSessionHas('error', 'Errore durante la creazione dell\'associazione. Riprova.')->assertSessionHasInput('nome', 'Rotta');
        $this->assertFalse(Associazione::query()->where('email', 'rotta@example.com')->exists());
    }

    public function test_si_clonano_le_configurazioni_anche_in_un_associazione_che_c_e_gia(): void
    {
        $sorgente = Associazione::factory()->create();
        Sede::create(['associazione_id' => $sorgente->id, 'nome' => 'Sede Clonabile']);
        $destinazione = Associazione::factory()->create(['nome' => 'Destinazione', 'email' => 'destinazione@example.com']);
        $dati = ['nome' => 'Destinazione', 'email' => 'destinazione@example.com', 'attiva' => '1', 'clone_from_assoc_id' => $sorgente->id, 'clone_sedi' => '1'];
        $this->actingAs(Utente::factory()->superAdmin()->create())->put(route('associazioni.update', $destinazione), $dati)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sedi', ['associazione_id' => $destinazione->id]);
        $this->put(route('associazioni.update', $destinazione), $dati + ['clone_enable' => '1'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseHas('sedi', ['associazione_id' => $destinazione->id, 'nome' => 'Sede Clonabile']);
    }

    public function test_un_amministratore_che_diventa_super_admin_lascia_l_associazione(): void
    {
        $associazione = Associazione::factory()->create();
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $this->actingAs(Utente::factory()->superAdmin()->create())->put(route('amministratori.update', $utente), ['nome' => 'Ada', 'cognome' => 'Sala', 'email' => $utente->email, 'ruolo' => Utente::RUOLO_SUPER_ADMIN, 'associazione_id' => $associazione->id, 'conferma_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame([Utente::RUOLO_SUPER_ADMIN, null], [$utente->fresh()->ruolo, $utente->fresh()->associazione_id]);
    }

    public function test_con_l_anno_sociale_la_scheda_non_offre_altri_tipi_di_scadenza(): void
    {
        $associazione = Associazione::factory()->create();
        $scheda = fn () => $this->actingAs(Utente::factory()->superAdmin()->create())->get(route('associazioni.index', ['edit' => $associazione->id]))->assertOk();
        $scheda()->assertSee('Anno Solare (31 Dicembre)')->assertDontSee('Si cambia in Configurazioni → Tesseramento');
        $associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 1, 'anno_sociale_mese' => 9]);
        $scheda()->assertSee('Anno sociale')->assertSee('Si cambia in Configurazioni → Tesseramento')->assertDontSee('Anno Solare (31 Dicembre)');
    }
}
