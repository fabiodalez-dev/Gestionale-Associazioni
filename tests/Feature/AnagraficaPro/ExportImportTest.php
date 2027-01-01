<?php

namespace Tests\Feature\AnagraficaPro;

use App\Exports\AnagraficaPro\LibroSociSheet;
use App\Exports\AnagraficaPro\SociSheet;
use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * f.25 PIANO-VITA-SOCIALE: export Excel multi-foglio (Soci, Tessere anno,
 * Quote anno, Libro soci) + import di aggiornamento con anteprima diff.
 */
class ExportImportTest extends TestCase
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

    private function csv(array $righe): UploadedFile
    {
        $contenuto = implode("\n", array_map(fn (array $r) => implode(',', $r), $righe));

        return UploadedFile::fake()->createWithContent('aggiornamento.csv', $contenuto);
    }

    public function test_pagina_export_import_accessibile_e_protetta(): void
    {
        // Guest prima di autenticarsi: actingAs persiste per tutto il test
        $this->get('/export-import')->assertRedirect();

        $this->actingAs($this->admin)->get('/export-import')->assertOk()
            ->assertSee('Export Excel multi-foglio')
            ->assertSee('Import di aggiornamento soci');
    }

    public function test_export_multifoglio_scarica_un_xlsx(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id]);
        Quota::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id]);

        $response = $this->actingAs($this->admin)->get('/export-import/export?anno='.OraItaliana::oggi()->year);

        $response->assertOk();
        $this->assertStringContainsString(
            '.xlsx',
            (string) $response->headers->get('Content-Disposition')
        );
    }

    public function test_chi_non_e_ammesso_resta_fuori_dai_fogli_e_dal_conto(): void
    {
        foreach (['Attivi' => Socio::STATO_ATTIVO, 'Cessati' => Socio::STATO_RADIATO, 'Attesa' => Socio::STATO_IN_ATTESA, 'Pagamento' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO, 'Respinti' => Socio::STATO_NON_AMMESSO] as $cognome => $stato) {
            Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => $cognome, 'stato' => $stato, 'data_iscrizione' => '2026-01-10']);
        }

        // Nel libro soci solo chi è stato ammesso, con i numeri di seguito
        $libro = (new LibroSociSheet($this->associazione))->collection();
        $this->assertEqualsCanonicalizing(['Attivi', 'Cessati'], $libro->pluck(2)->all());
        $this->assertSame([1, 2], $libro->pluck(0)->all());
        $this->assertSame(['Attesa', 'Attivi', 'Cessati', 'Pagamento'], (new SociSheet($this->associazione))->query()->pluck('cognome')->all());

        $this->actingAs($this->admin)->get('/export-import/export?anno=2026')->assertOk();
        $this->assertSame(4, Activity::query()->where('event', 'esportato')->sole()->properties['righe']);
    }

    /**
     * Round-trip con PhpSpreadsheet 5: il file xlsx esportato, reimportato senza
     * modifiche, viene letto per intero e non produce differenze né errori.
     */
    public function test_export_xlsx_reimportato_senza_modifiche_non_produce_differenze(): void
    {
        Socio::factory()->count(2)->sequence(['numero_socio' => '001'], ['numero_socio' => '002'])
            ->create(['associazione_id' => $this->associazione->id]);

        $export = $this->actingAs($this->admin)->get('/export-import/export?anno='.OraItaliana::oggi()->year);
        $export->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $export->baseResponse);
        $percorso = tempnam(sys_get_temp_dir(), 'export').'.xlsx';
        copy($export->baseResponse->getFile()->getPathname(), $percorso);

        $response = $this->actingAs($this->admin)->post('/export-import/import/anteprima', [
            'file' => new UploadedFile($percorso, 'anagrafica.xlsx', null, null, true),
        ]);
        @unlink($percorso);

        $response->assertOk();
        $report = $response->viewData('report');
        $this->assertSame(2, $report['invariati']);
        $this->assertSame([], $report['modifiche']);
        $this->assertSame([], $report['non_trovati']);
        $this->assertSame([], $report['errori']);
    }

    public function test_anteprima_mostra_il_diff_senza_scrivere(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'numero_socio' => '042',
            'telefono' => '3330000000',
            'citta' => 'Milano',
        ]);

        $response = $this->actingAs($this->admin)->post('/export-import/import/anteprima', [
            'file' => $this->csv([
                ['numero_socio', 'telefono', 'citta'],
                ['042', '3399998888', 'Torino'],
            ]),
        ]);

        $response->assertOk();
        $response->assertSee('Differenze da applicare');
        $response->assertSee('3330000000'); // valore attuale
        $response->assertSee('3399998888'); // nuovo valore
        $response->assertSee('Torino');

        // Anteprima = nessuna scrittura
        $socio->refresh();
        $this->assertSame('3330000000', $socio->telefono);
        $this->assertSame('Milano', $socio->citta);
    }

    public function test_applica_aggiorna_i_soci_con_match_per_numero_o_email(): void
    {
        $perNumero = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'numero_socio' => '001',
            'citta' => 'Roma',
        ]);
        $perEmail = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'numero_socio' => '002',
            'email' => 'via.email@example.com',
            'telefono' => null,
        ]);

        $file = $this->csv([
            ['numero_socio', 'email', 'telefono', 'citta'],
            ['001', '', '', 'Napoli'],
            ['', 'VIA.EMAIL@example.com', '3471234567', ''],
        ]);

        $anteprima = $this->actingAs($this->admin)->post('/export-import/import/anteprima', ['file' => $file]);
        $anteprima->assertOk();

        $token = session('anagrafica_pro_import')['token'];

        $applica = $this->actingAs($this->admin)->post('/export-import/import/applica', ['token' => $token]);
        $applica->assertRedirect(route('export-import.index'));
        $applica->assertSessionHas('success');

        $this->assertSame('Napoli', $perNumero->refresh()->citta);
        $this->assertSame('3471234567', $perEmail->refresh()->telefono);

        // L'aggiornamento è tracciato nello storico
        $this->assertDatabaseHas('storico_attivita_socio', [
            'socio_id' => $perNumero->id,
            'tipo_attivita' => 'Modifica Anagrafica',
        ]);
    }

    public function test_celle_vuote_non_svuotano_i_campi(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'numero_socio' => '007',
            'telefono' => '3215554433',
        ]);

        $this->actingAs($this->admin)->post('/export-import/import/anteprima', [
            'file' => $this->csv([
                ['numero_socio', 'telefono', 'citta'],
                ['007', '', 'Bari'],
            ]),
        ])->assertOk();

        $token = session('anagrafica_pro_import')['token'];
        $this->actingAs($this->admin)->post('/export-import/import/applica', ['token' => $token]);

        $socio->refresh();
        $this->assertSame('3215554433', $socio->telefono); // intatto
        $this->assertSame('Bari', $socio->citta);
    }

    public function test_righe_non_abbinate_e_isolamento_tenant(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create([
            'associazione_id' => $altra->id,
            'numero_socio' => '999',
            'citta' => 'Estero',
        ]);

        $response = $this->actingAs($this->admin)->post('/export-import/import/anteprima', [
            'file' => $this->csv([
                ['numero_socio', 'citta'],
                ['999', 'Hackerata'], // socio di un ALTRO tenant: non deve matchare
            ]),
        ]);

        $response->assertOk();
        $response->assertSee('non abbinate');

        $token = session('anagrafica_pro_import')['token'];
        $this->actingAs($this->admin)->post('/export-import/import/applica', ['token' => $token]);

        $this->assertSame('Estero', $estraneo->refresh()->citta);
    }

    public function test_applica_con_token_non_valido_viene_rifiutato(): void
    {
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '010']);

        $this->actingAs($this->admin)->post('/export-import/import/anteprima', [
            'file' => $this->csv([
                ['numero_socio', 'citta'],
                ['010', 'Genova'],
            ]),
        ])->assertOk();

        $response = $this->actingAs($this->admin)->post('/export-import/import/applica', [
            'token' => '00000000-0000-0000-0000-000000000000',
        ]);

        $response->assertRedirect(route('export-import.index'));
        $response->assertSessionHas('error');
    }

    public function test_email_duplicata_nel_file_viene_segnalata_come_errore(): void
    {
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'email' => 'occupata@example.com',
        ]);
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'numero_socio' => '020',
            'email' => 'libera@example.com',
        ]);

        $response = $this->actingAs($this->admin)->post('/export-import/import/anteprima', [
            'file' => $this->csv([
                ['numero_socio', 'email'],
                ['020', 'occupata@example.com'], // andrebbe in conflitto con un altro socio
            ]),
        ]);

        $response->assertOk();
        $response->assertSee('Righe con errori');
    }
}
