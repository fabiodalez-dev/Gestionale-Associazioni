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
use Spatie\Permission\Models\Role;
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

    public function test_widget_al_massimo_cinque_certificati_da_sistemare(): void
    {
        $this->attivaAsd($this->associazione);
        foreach (range(1, 6) as $i) {
            $this->certificato($this->socio(['cognome' => 'Xscaduto'.$i]), ['data_scadenza' => '2026-11-0'.$i]);
        }

        $html = (string) $this->actingAs($this->admin)->get('/dashboard')->assertOk()->getContent();
        $widget = substr($html, (int) strpos($html, 'data-widget="certificati-medici"'));
        $widget = substr($widget, 0, (int) strpos($widget, '</ul>'));

        $this->assertSame(5, substr_count($widget, '<li>'));
        // I più vecchi per primi: resta fuori quello scaduto più di recente
        $this->assertStringContainsString('Xscaduto1', $widget);
        $this->assertStringNotContainsString('Xscaduto6', $widget);
    }

    public function test_senza_permesso_sui_documenti_niente_widget_menu_ne_badge(): void
    {
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();
        $this->certificato($socio, ['data_scadenza' => '2026-11-30']);

        // Vede i soci ma non i documenti: il certificato è un documento del fascicolo
        Role::findOrCreate('solo_soci', 'web')->syncPermissions(['soci.view']);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles(['solo_soci']);
        $this->assertTrue($utente->can('soci.view'));
        $this->assertFalse($utente->can('documenti.view'));

        $this->actingAs($utente)->get('/dashboard')->assertOk()
            ->assertDontSee('data-widget="certificati-medici"', false)
            ->assertDontSee('data-gruppo="sport"', false);
        $this->actingAs($utente)->get("/soci/{$socio->id}")->assertOk()
            ->assertDontSee('data-stato-certificato', false);
    }

    public function test_messaggi_e_nomi_dei_campi_del_certificato_in_italiano(): void
    {
        Storage::fake('local');
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();
        $file = fn () => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf');

        $richieste = [
            'scheda del socio' => fn (array $dati) => $this->actingAs($this->admin)->post("/soci/{$socio->id}/documenti", ['file' => $file()] + $dati),
            'documenti soci' => fn (array $dati) => $this->actingAs($this->admin)->post(route('documenti-socio.store'), ['socio_id' => $socio->id, 'document_file' => $file()] + $dati),
        ];

        foreach ($richieste as $dove => $invia) {
            $invia(['tipo_documento' => 'certificato_medico'])->assertSessionHasErrors([
                'sottotipo' => 'Indica il tipo di certificato medico (agonistico, non agonistico o esenzione).',
                'data_scadenza' => 'Indica la scadenza del certificato medico.',
            ]);

            $invia([
                'tipo_documento' => 'certificato_medico',
                'sottotipo' => 'sportivo',
                'data_rilascio' => '2026-12-20',
                'data_scadenza' => '2026-12-01',
            ])->assertSessionHasErrors([
                'sottotipo' => 'Il valore selezionato per tipo di certificato non è valido.',
                'data_rilascio' => 'La data di rilascio non può essere nel futuro.',
                'data_scadenza' => 'La scadenza non può essere precedente alla data di rilascio.',
            ]);

            $this->assertSame(0, DocumentoSocio::query()->count(), $dove);
        }
    }

    public function test_errore_nel_caricamento_riapre_il_tab_documenti_con_i_dati_inseriti(): void
    {
        Storage::fake('local');
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();

        $this->actingAs($this->admin)->from("/soci/{$socio->id}")->followingRedirects()->post("/soci/{$socio->id}/documenti", [
            'file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'descrizione' => 'Visita di dicembre',
            'tipo_documento' => 'certificato_medico',
            'data_rilascio' => '2026-12-01',
            'data_scadenza' => '2027-12-01',
        ])
            ->assertOk()
            ->assertSee('class="tab-pane fade show active" id="tab-documenti"', false)
            ->assertSee('value="Visita di dicembre"', false)
            ->assertSee('<option value="certificato_medico" selected>', false)
            ->assertSee('id="doc_rilascio" name="data_rilascio" value="2026-12-01"', false)
            ->assertSee('id="doc_scadenza" name="data_scadenza" value="2027-12-01"', false)
            ->assertDontSee('id="doc_certificato" style="display: none;"', false)
            ->assertSee('<div class="invalid-feedback">Indica il tipo di certificato medico (agonistico, non agonistico o esenzione).</div>', false);
    }

    public function test_errore_dai_documenti_soci_ripropone_tipo_e_dati_del_certificato(): void
    {
        Storage::fake('local');
        $this->attivaAsd($this->associazione);
        $socio = $this->socio();

        $this->actingAs($this->admin)->from(route('documenti-socio.index'))->followingRedirects()->post(route('documenti-socio.store'), [
            'socio_id' => $socio->id,
            'document_file' => UploadedFile::fake()->create('certificato.pdf', 50, 'application/pdf'),
            'tipo_documento' => 'certificato_medico',
            'sottotipo' => 'agonistico',
            'data_rilascio' => '2026-12-01',
        ])
            ->assertOk()
            ->assertSee('<option value="certificato_medico" selected>', false)
            ->assertSee('<option value="agonistico" selected>', false)
            ->assertSee('id="data_rilascio_doc" name="data_rilascio" value="2026-12-01"', false)
            ->assertDontSee('id="certificato_doc" style="display: none;"', false);
    }

    /**
     * CodeRabbit su #90: escape vuoto in fputcsv. Un cognome con backslash
     * e virgolette resta in una cella sola (otto colonne per riga).
     */
    public function test_export_con_virgolette_e_backslash_resta_una_riga_di_otto_colonne(): void
    {
        $this->attivaAsd($this->associazione);
        $socio = $this->socio(['nome' => 'Sara', 'cognome' => 'Rossi\\";=1+1;X']);
        $this->certificato($socio, ['data_scadenza' => '2026-11-30']);

        $csv = $this->actingAs($this->admin)->get('/certificati-medici/export')->assertOk()->streamedContent();

        $righe = array_values(array_filter(preg_split('/\r?\n/', substr($csv, 3)) ?: []));
        $this->assertCount(2, $righe);
        $colonne = str_getcsv($righe[1], ';', '"', '');
        $this->assertCount(8, $colonne);
        $this->assertSame('Rossi\\";=1+1;X', $colonne[0]);
        $this->assertSame('Sara', $colonne[1]);
    }
}
