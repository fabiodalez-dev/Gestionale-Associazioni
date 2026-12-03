<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\PrestitoAttrezzatura;
use App\Models\Spazio;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AttrezzaturaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    public function test_ospite_viene_rediretto_al_login(): void
    {
        $this->get('/attrezzature')->assertRedirect('/login');
    }

    public function test_index_mostra_solo_le_attrezzature_del_tenant(): void
    {
        $altra = Associazione::factory()->create();

        Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Proiettore HD']);
        Attrezzatura::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Casse Altrui']);

        $response = $this->actingAs($this->admin)->get('/attrezzature');

        $response->assertOk();
        $response->assertViewIs('spazi-risorse.attrezzature.index');
        $response->assertSee('Proiettore HD');
        $response->assertDontSee('Casse Altrui');
    }

    public function test_ricerca_per_nome_e_ubicazione(): void
    {
        Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Tavolo pieghevole', 'descrizione' => null, 'ubicazione' => 'Cantina']);
        Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sedie', 'descrizione' => null, 'ubicazione' => 'Soffitta']);

        $response = $this->actingAs($this->admin)->get('/attrezzature?search=Cantina');
        $response->assertOk();
        $this->assertCount(1, $response->viewData('attrezzature'));
        $response->assertSee('Tavolo pieghevole');
    }

    public function test_filtro_per_stato(): void
    {
        Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Buona', 'stato' => Attrezzatura::STATO_BUONO]);
        Attrezzatura::factory()->fuoriUso()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rotta']);

        $response = $this->actingAs($this->admin)->get('/attrezzature?stato='.Attrezzatura::STATO_FUORI_USO);
        $response->assertOk();
        $this->assertCount(1, $response->viewData('attrezzature'));
        $response->assertSee('Rotta');
    }

    public function test_creazione_attrezzatura_con_virgola_decimale(): void
    {
        $response = $this->actingAs($this->admin)->post('/attrezzature', [
            'nome' => 'Microfono',
            'quantita' => 3,
            'valore_unitario' => '49,90',
            'stato' => Attrezzatura::STATO_BUONO,
        ]);

        $response->assertRedirect(route('attrezzature.index'));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('attrezzature', [
            'nome' => 'Microfono',
            'quantita' => 3,
            'valore_unitario' => '49.90',
            'associazione_id' => $this->associazione->id,
        ]);
    }

    public function test_validazione_stato_non_valido(): void
    {
        $response = $this->actingAs($this->admin)
            ->from('/attrezzature')
            ->post('/attrezzature', [
                'nome' => 'X',
                'quantita' => 1,
                'stato' => 'distrutto',
            ]);

        $response->assertSessionHasErrors('stato');
        $this->assertDatabaseCount('attrezzature', 0);
    }

    public function test_spazio_di_altro_tenant_rifiutato(): void
    {
        $altra = Associazione::factory()->create();
        $spazioAltrui = Spazio::factory()->create(['associazione_id' => $altra->id]);

        $response = $this->actingAs($this->admin)
            ->from('/attrezzature')
            ->post('/attrezzature', [
                'nome' => 'Hack',
                'quantita' => 1,
                'stato' => Attrezzatura::STATO_BUONO,
                'spazio_id' => $spazioAltrui->id,
            ]);

        $response->assertSessionHasErrors('spazio_id');
        $this->assertDatabaseMissing('attrezzature', ['nome' => 'Hack']);
    }

    public function test_aggiornamento_non_riduce_sotto_il_prestato(): void
    {
        $attrezzatura = Attrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'quantita' => 5,
        ]);
        // 3 pezzi attualmente in prestito
        PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $attrezzatura->id,
            'quantita' => 3,
        ]);

        $response = $this->actingAs($this->admin)
            ->from('/attrezzature')
            ->put("/attrezzature/{$attrezzatura->id}", [
                'nome' => $attrezzatura->nome,
                'quantita' => 2,
                'stato' => Attrezzatura::STATO_BUONO,
            ]);

        $response->assertSessionHasErrors('quantita');
        $this->assertSame(5, $attrezzatura->fresh()->quantita);
    }

    /**
     * Regressione race TOCTOU (review round 3 #9): la riduzione della quantità
     * verifica i pezzi in prestito e poi salva. Simuliamo un prestito
     * concorrente che arriva DENTRO la transazione del controller, appena
     * prima della rilettura sotto lock (hook eloquent.retrieved sul re-read
     * bloccato). Il ricontrollo deve impedire di lasciare quantita < pezzi in
     * prestito.
     */
    public function test_riduzione_quantita_race_bloccata_dal_ricontrollo_in_transazione(): void
    {
        $attrezzatura = Attrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'quantita' => 5,
        ]);
        // 1 pezzo in prestito al momento della validazione → ridurre a 2 sembra ok
        PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $attrezzatura->id,
            'quantita' => 1,
        ]);

        $associazioneId = $this->associazione->id;
        $attrezzaturaId = $attrezzatura->id;

        // La PRIMA rilettura è il route-model binding (stato: 1 in prestito).
        // Il competitor viene iniettato alla SECONDA rilettura, cioè quando il
        // controller rilegge l'attrezzatura sotto lock dentro la transazione:
        // porta i pezzi in prestito a 1+2 = 3 > 2 richiesti. Senza il fix questa
        // seconda lettura non esiste e la quantità scenderebbe a 2 lasciando 3
        // pezzi in prestito (invariante quantita >= in_prestito violata).
        $letture = 0;
        Event::listen(
            'eloquent.retrieved: '.Attrezzatura::class,
            function (Attrezzatura $att) use ($attrezzaturaId, $associazioneId, &$letture): void {
                if ($att->id !== $attrezzaturaId) {
                    return;
                }
                $letture++;
                if ($letture !== 2) {
                    return;
                }

                PrestitoAttrezzatura::factory()->create([
                    'associazione_id' => $associazioneId,
                    'attrezzatura_id' => $attrezzaturaId,
                    'quantita' => 2,
                ]);
            }
        );

        $response = $this->actingAs($this->admin)
            ->from('/attrezzature')
            ->put("/attrezzature/{$attrezzatura->id}", [
                'nome' => $attrezzatura->nome,
                'quantita' => 2,
                'stato' => Attrezzatura::STATO_BUONO,
            ]);

        $response->assertSessionHasErrors('quantita');
        // La quantità NON è scesa: il ricontrollo sotto lock ha visto la
        // disponibilità ridotta dal competitor e ha abortito la transazione (su
        // sqlite anche il competitor viene rimosso dal rollback). L'invariante
        // quantita >= pezzi in prestito regge. Senza il fix la quantità sarebbe
        // scesa a 2 con 3 pezzi in prestito.
        $this->assertSame(5, $attrezzatura->fresh()->quantita);
        $this->assertLessThanOrEqual(
            (int) $attrezzatura->fresh()->quantita,
            $attrezzatura->fresh()->quantitaInPrestito(),
            'I pezzi in prestito non devono mai superare la quantità totale.'
        );
    }

    public function test_aggiornamento_di_altro_tenant_restituisce_404(): void
    {
        $altrui = Attrezzatura::factory()->create(['nome' => 'Riservata']);

        $this->actingAs($this->admin)->put("/attrezzature/{$altrui->id}", [
            'nome' => 'Hack',
            'quantita' => 1,
            'stato' => Attrezzatura::STATO_BUONO,
        ])->assertNotFound();

        $this->assertSame('Riservata', $altrui->fresh()->nome);
    }

    public function test_eliminazione_bloccata_con_prestiti_attivi(): void
    {
        $attrezzatura = Attrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'quantita' => 2,
        ]);
        PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $attrezzatura->id,
            'quantita' => 1,
        ]);

        $response = $this->actingAs($this->admin)->delete("/attrezzature/{$attrezzatura->id}");

        $response->assertSessionHas('error');
        $this->assertDatabaseHas('attrezzature', ['id' => $attrezzatura->id]);
    }

    public function test_codice_inventario_assegnato_in_automatico_e_progressivo(): void
    {
        $altra = Associazione::factory()->create();
        Attrezzatura::factory()->create(['associazione_id' => $altra->id]);

        $this->actingAs($this->admin)->post('/attrezzature', ['nome' => 'Primo', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO]);
        $this->actingAs($this->admin)->post('/attrezzature', ['nome' => 'Secondo', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO, 'codice_inventario' => 'att-000041']);
        $this->actingAs($this->admin)->post('/attrezzature', ['nome' => 'Terzo', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO]);

        $codici = Attrezzatura::allTenants()->where('associazione_id', $this->associazione->id)->pluck('codice_inventario', 'nome')->all();
        $this->assertSame('ATT-000001', $codici['Primo']);
        // Inserito a mano: normalizzato in maiuscolo
        $this->assertSame('ATT-000041', $codici['Secondo']);
        // Il progressivo riparte dal massimo già usato
        $this->assertSame('ATT-000042', $codici['Terzo']);
        // Le altre associazioni hanno la loro numerazione
        $this->assertSame('ATT-000001', Attrezzatura::allTenants()->where('associazione_id', $altra->id)->value('codice_inventario'));
    }

    public function test_codice_inventario_unico_per_associazione(): void
    {
        $esistente = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'codice_inventario' => 'MIC-1']);
        $altra = Associazione::factory()->create();
        Attrezzatura::factory()->create(['associazione_id' => $altra->id, 'codice_inventario' => 'CASSA-1']);

        $this->actingAs($this->admin)->from('/attrezzature')->post('/attrezzature', [
            'nome' => 'Doppione', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO, 'codice_inventario' => 'mic-1',
        ])->assertSessionHasErrors('codice_inventario');

        // Lo stesso codice in un'altra associazione è ammesso
        $this->actingAs($this->admin)->post('/attrezzature', [
            'nome' => 'Cassa', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO, 'codice_inventario' => 'CASSA-1',
        ])->assertSessionHasNoErrors();

        // In modifica il proprio codice non conta come doppione, e lasciarlo vuoto lo mantiene
        $this->actingAs($this->admin)->put("/attrezzature/{$esistente->id}", [
            'nome' => 'Microfono', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO, 'codice_inventario' => 'MIC-1',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put("/attrezzature/{$esistente->id}", [
            'nome' => 'Microfono', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO, 'codice_inventario' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame('MIC-1', $esistente->fresh()->codice_inventario);

        $this->actingAs($this->admin)->from('/attrezzature')->post('/attrezzature', [
            'nome' => 'Spazi', 'quantita' => 1, 'stato' => Attrezzatura::STATO_BUONO, 'codice_inventario' => 'CON SPAZI',
        ])->assertSessionHasErrors('codice_inventario');
    }

    public function test_categoria_stato_perso_e_ricerca_per_codice(): void
    {
        $this->actingAs($this->admin)->post('/attrezzature', [
            'nome' => 'Cassa persa',
            'quantita' => 1,
            'stato' => Attrezzatura::STATO_PERSO,
            'categoria' => ' Audio ',
            'codice_inventario' => 'AUD-7',
        ])->assertSessionHasNoErrors();
        Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sedia', 'categoria' => 'Arredi']);

        $this->assertDatabaseHas('attrezzature', ['nome' => 'Cassa persa', 'stato' => 'perso', 'categoria' => 'Audio']);

        $response = $this->actingAs($this->admin)->get('/attrezzature?search=AUD-7');
        $this->assertCount(1, $response->viewData('attrezzature'));
        $response->assertSee('Perso');

        $response = $this->actingAs($this->admin)->get('/attrezzature?categoria=Arredi');
        $this->assertCount(1, $response->viewData('attrezzature'));
        $response->assertSee('Sedia');
        $this->assertSame(['Arredi', 'Audio'], $response->viewData('categorie'));
    }

    public function test_la_migration_assegna_i_codici_alle_attrezzature_esistenti(): void
    {
        $altra = Associazione::factory()->create();
        $prima = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'created_at' => now()->subDays(2)]);
        $seconda = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'created_at' => now()->subDay()]);
        $altrui = Attrezzatura::factory()->create(['associazione_id' => $altra->id]);

        $migration = require database_path('migrations/2026_12_02_100000_add_codice_categoria_to_attrezzature.php');
        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('revisioni_inventario_letture');
        Schema::dropIfExists('revisioni_inventario_righe');
        $migration->down();
        $migration->up();
        Schema::enableForeignKeyConstraints();

        $this->assertSame('ATT-000001', DB::table('attrezzature')->where('id', $prima->id)->value('codice_inventario'));
        $this->assertSame('ATT-000002', DB::table('attrezzature')->where('id', $seconda->id)->value('codice_inventario'));
        $this->assertSame('ATT-000001', DB::table('attrezzature')->where('id', $altrui->id)->value('codice_inventario'));
    }

    public function test_eliminazione_senza_prestiti(): void
    {
        $attrezzatura = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->delete("/attrezzature/{$attrezzatura->id}")
            ->assertRedirect(route('attrezzature.index'));

        $this->assertDatabaseMissing('attrezzature', ['id' => $attrezzatura->id]);
    }
}
