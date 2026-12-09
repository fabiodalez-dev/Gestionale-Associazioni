<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — certificati medici nel gestionale: widget della dashboard,
 * elenco con filtri ed export, caricamento con sottotipo e scadenza, badge
 * nella scheda del socio.
 */
class CertificatiDashboardTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + ['associazione_id' => $this->associazione->id, 'data_nascita' => '1990-05-01']);
    }

    /**
     * @return array{scaduto: Socio, in_scadenza: Socio, valido: Socio, mancante: Socio}
     */
    private function scenario(): array
    {
        $scaduto = $this->socio(['nome' => 'Sara', 'cognome' => 'Xscaduti']);
        $this->certificato($scaduto, ['data_scadenza' => '2026-11-30']);
        $inScadenza = $this->socio(['nome' => 'Ivo', 'cognome' => 'Ximminenti']);
        $this->certificato($inScadenza, ['data_scadenza' => '2026-12-20', 'sottotipo' => 'agonistico']);
        $valido = $this->socio(['nome' => 'Vera', 'cognome' => 'Xvalenti']);
        $this->certificato($valido, ['data_scadenza' => '2027-09-01']);
        $mancante = $this->socio(['nome' => 'Mino', 'cognome' => 'Xmancini']);

        return ['scaduto' => $scaduto, 'in_scadenza' => $inScadenza, 'valido' => $valido, 'mancante' => $mancante];
    }

    public function test_widget_in_dashboard_con_conteggi_e_certificati_da_sistemare(): void
    {
        $this->attivaAsd($this->associazione);
        $this->scenario();

        $html = (string) $this->actingAs($this->admin)->get('/dashboard')
            ->assertOk()
            ->assertSee('data-widget="certificati-medici"', false)
            ->assertSeeInOrder(['Scaduto: 1', 'Mancante: 1', 'In scadenza: 1', 'Valido: 1', 'Esente: 0'])
            ->assertSeeInOrder(['Sara Xscaduti', 'scaduto da 9 gg', 'Ivo Ximminenti', 'scade tra 11 gg'])
            ->getContent();

        // Nel widget solo i certificati da sistemare (il nome compare altrove, es. attività recente)
        $widget = substr($html, (int) strpos($html, 'data-widget="certificati-medici"'));
        $widget = substr($widget, 0, (int) strpos($widget, '</ul>'));
        $this->assertStringNotContainsString('Vera Xvalenti', $widget);
        $this->assertStringNotContainsString('Mino Xmancini', $widget);
    }

    public function test_widget_assente_senza_permessi_spento_o_in_vista_globale(): void
    {
        $this->scenario();
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertDontSee('data-widget="certificati-medici"', false);

        $this->attivaAsd($this->associazione);
        // Il volontario vede i documenti ma non l'anagrafica dei soci
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);
        $this->assertTrue($volontario->can('documenti.view'));
        $this->assertFalse($volontario->can('soci.view'));
        $this->actingAs($volontario)->get('/dashboard')->assertOk()->assertDontSee('data-widget="certificati-medici"', false);

        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->actingAs($superAdmin)->get('/dashboard')->assertOk()->assertDontSee('data-widget="certificati-medici"', false);
        $this->actingAs($superAdmin)->withSession(['associazione_id' => $this->associazione->id])
            ->get('/dashboard')->assertOk()->assertSee('data-widget="certificati-medici"', false);
    }

    public function test_elenco_filtri_ricerca_ed_export(): void
    {
        $this->attivaAsd($this->associazione);
        $this->scenario();

        $this->actingAs($this->admin)->get('/certificati-medici')
            ->assertOk()
            // Prima i certificati da sistemare
            ->assertSeeInOrder(['Xscaduti', 'Xmancini', 'Ximminenti', 'Xvalenti']);

        $this->actingAs($this->admin)->get('/certificati-medici?stato=in_scadenza')
            ->assertOk()->assertSee('Ximminenti')->assertSee('Agonistico')->assertDontSee('Xvalenti')->assertDontSee('Xscaduti');

        $this->actingAs($this->admin)->get('/certificati-medici?cerca=xvalen')
            ->assertOk()->assertSee('Xvalenti')->assertDontSee('Ximminenti');

        $csv = $this->actingAs($this->admin)->get('/certificati-medici/export?stato=scaduto')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->streamedContent();
        $this->assertStringContainsString('Cognome;Nome;"Numero socio"', $csv);
        $this->assertStringContainsString('Xscaduti;Sara', $csv);
        $this->assertStringContainsString('30/11/2026', $csv);
        $this->assertStringNotContainsString('Xvalenti', $csv);
    }

    public function test_caricamento_in_modalita_asd_richiede_sottotipo_e_scadenza(): void
    {
        Storage::fake('local');
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();

        $this->actingAs($this->admin)->post("/soci/{$socio->id}/documenti", [
            'file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
        ])->assertSessionHasErrors(['sottotipo', 'data_scadenza']);

        $this->actingAs($this->admin)->post("/soci/{$socio->id}/documenti", [
            'file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
            'sottotipo' => 'agonistico',
            'data_rilascio' => '2026-12-01',
            'data_scadenza' => '2026-11-30',
        ])->assertSessionHasErrors(['data_scadenza']);

        $this->actingAs($this->admin)->post("/soci/{$socio->id}/documenti", [
            'file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
            'sottotipo' => 'agonistico',
            'data_rilascio' => '2026-12-01',
            'data_scadenza' => '2027-12-01',
        ])->assertSessionHasNoErrors()->assertRedirect(route('soci.show', [$socio, 'tab' => 'documenti']));

        $documento = DocumentoSocio::query()->where('socio_id', $socio->id)->sole();
        $this->assertSame('agonistico', $documento->sottotipo);
        $this->assertSame('2026-12-01', $documento->data_rilascio->toDateString());

        // Altri tipi di documento: sottotipo e rilascio non salvati, scadenza facoltativa
        $this->actingAs($this->admin)->post("/soci/{$socio->id}/documenti", [
            'file' => UploadedFile::fake()->create('carta.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'documento_identita',
            'sottotipo' => 'agonistico',
            'data_rilascio' => '2026-01-01',
        ])->assertSessionHasNoErrors();
        $carta = DocumentoSocio::query()->where('nome_file', 'carta.pdf')->sole();
        $this->assertNull($carta->sottotipo);
        $this->assertNull($carta->data_rilascio);

        // Scheda: badge del certificato e sottotipo nel tab Documenti
        $this->actingAs($this->admin)->get("/soci/{$socio->id}")
            ->assertOk()
            ->assertSee('data-stato-certificato="valido"', false)
            ->assertSee('Agonistico · rilasciato il 01/12/2026', false);
    }

    public function test_caricamento_senza_modalita_asd_come_prima(): void
    {
        Storage::fake('local');
        $socio = $this->socio();

        $this->actingAs($this->admin)->post("/soci/{$socio->id}/documenti", [
            'file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get("/soci/{$socio->id}")->assertOk()->assertDontSee('data-stato-certificato', false);
    }

    public function test_caricamento_dai_documenti_soci_con_tipo_e_sottotipo(): void
    {
        Storage::fake('local');
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();

        $this->actingAs($this->admin)->post(route('documenti-socio.store'), [
            'socio_id' => $socio->id,
            'document_file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
        ])->assertSessionHasErrors(['sottotipo', 'data_scadenza']);

        $this->actingAs($this->admin)->post(route('documenti-socio.store'), [
            'socio_id' => $socio->id,
            'document_file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
            'sottotipo' => 'non_agonistico',
            'data_scadenza' => '2027-10-10',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('documenti_socio', [
            'socio_id' => $socio->id,
            'tipo_documento' => 'certificato_medico',
            'sottotipo' => 'non_agonistico',
        ]);

        $this->actingAs($this->admin)->get(route('documenti-socio.index'))->assertOk()->assertSee('Tipo di certificato');
    }
}
