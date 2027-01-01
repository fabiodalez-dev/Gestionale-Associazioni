<?php

namespace Tests\Feature\Soci;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\ImportAggiornamentoService;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

/**
 * Issue #59: dati di nascita ricavati dal codice fiscale (decodifica,
 * compilazione dei soli campi vuoti, avvisi di incoerenza) nel form socio,
 * nel modulo pubblico e negli import.
 */
class CodiceFiscaleDecoderTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private const CF_MASCHIO_ROMA = 'RSSMRA85T10H501O';

    private const CF_FEMMINA_MILANO = 'BNCNNA90C55F205O';

    /** Stesso codice di NRELCU80E05F205Q con le cifre del comune omocodiche. */
    private const CF_OMOCODICO = 'NRELCU80E05FNLRL';

    private const CF_ESTERO = 'MLLHNS70L01Z112A';

    /** Nato ad Abbadia Alpina (A003), comune soppresso. */
    private const CF_COMUNE_SOPPRESSO = 'VRDCRL50A20A003C';

    private CodiceFiscaleDecoder $decoder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decoder = new CodiceFiscaleDecoder;
    }

    public function test_decodifica_codice_maschile(): void
    {
        $d = $this->decoder->decodifica(strtolower(self::CF_MASCHIO_ROMA));

        $this->assertSame('1985-12-10', $d['data_nascita']);
        $this->assertSame('M', $d['sesso']);
        $this->assertSame('H501', $d['codice_catastale_nascita']);
        $this->assertSame('Roma', $d['luogo_nascita']);
        $this->assertSame('RM', $d['provincia_nascita']);
        $this->assertFalse($d['estero']);
        $this->assertFalse($d['soppresso']);
    }

    public function test_decodifica_codice_femminile(): void
    {
        $d = $this->decoder->decodifica(self::CF_FEMMINA_MILANO);

        $this->assertSame('1990-03-15', $d['data_nascita']);
        $this->assertSame('F', $d['sesso']);
        $this->assertSame('Milano', $d['luogo_nascita']);
        $this->assertSame('MI', $d['provincia_nascita']);
    }

    public function test_decodifica_codice_omocodico(): void
    {
        $d = $this->decoder->decodifica(self::CF_OMOCODICO);

        $this->assertNotNull($d);
        $this->assertSame('1980-05-05', $d['data_nascita']);
        $this->assertSame('F205', $d['codice_catastale_nascita']);
        $this->assertSame('Milano', $d['luogo_nascita']);
    }

    public function test_decodifica_nato_all_estero(): void
    {
        $d = $this->decoder->decodifica(self::CF_ESTERO);

        $this->assertTrue($d['estero']);
        $this->assertSame('Z112', $d['codice_catastale_nascita']);
        $this->assertSame('Germania', $d['luogo_nascita']);
        $this->assertSame('EE', $d['provincia_nascita']);
        $this->assertSame('1970-07-01', $d['data_nascita']);
    }

    public function test_decodifica_comune_soppresso(): void
    {
        $d = $this->decoder->decodifica(self::CF_COMUNE_SOPPRESSO);

        $this->assertTrue($d['soppresso']);
        $this->assertSame('Abbadia Alpina', $d['luogo_nascita']);
        $this->assertNull($d['provincia_nascita']);
        $this->assertSame('1950-01-20', $d['data_nascita']);
    }

    public function test_carattere_di_controllo_errato_non_decodifica(): void
    {
        $this->assertNull($this->decoder->decodifica('RSSMRA85T10H501A'));
        $this->assertNull($this->decoder->decodifica('RSSMRA85'));
        $this->assertNull($this->decoder->decodifica(null));
        $this->assertSame(['nome' => 'X', 'codice_fiscale' => 'RSSMRA85T10H501A'], $this->decoder->compila(['nome' => 'X', 'codice_fiscale' => 'RSSMRA85T10H501A']));
        $this->assertSame([], $this->decoder->incoerenze(['codice_fiscale' => 'RSSMRA85T10H501A', 'sesso' => 'F']));
    }

    public function test_compila_solo_i_campi_vuoti(): void
    {
        $dati = $this->decoder->compila([
            'codice_fiscale' => self::CF_MASCHIO_ROMA,
            'data_nascita' => '',
            'sesso' => null,
            'luogo_nascita' => 'Roma Capitale',
        ]);

        $this->assertSame('1985-12-10', $dati['data_nascita']);
        $this->assertSame('M', $dati['sesso']);
        $this->assertSame('Roma Capitale', $dati['luogo_nascita']);
        $this->assertSame('RM', $dati['provincia_nascita']);
        $this->assertSame('H501', $dati['codice_catastale_nascita']);
    }

    public function test_incoerenze_sono_avvisi_sui_dati_diversi(): void
    {
        $avvisi = $this->decoder->incoerenze([
            'codice_fiscale' => self::CF_MASCHIO_ROMA,
            'data_nascita' => '1985-12-11',
            'sesso' => 'F',
            'luogo_nascita' => 'roma',      // stesso comune, scritto diversamente: nessun avviso
            'provincia_nascita' => 'MI',
        ]);

        $this->assertCount(3, $avvisi);
        $this->assertStringContainsString('data di nascita', $avvisi[0]);
        $this->assertStringContainsString('sesso', $avvisi[1]);
        $this->assertStringContainsString('provincia di nascita', $avvisi[2]);
    }

    // ------------------------------------------------------------------
    // Form socio (creazione e modifica)
    // ------------------------------------------------------------------

    private function admin(Associazione $associazione): Utente
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);

        return $admin;
    }

    public function test_verifica_dati_restituisce_luogo_provincia_e_stato(): void
    {
        $associazione = Associazione::factory()->create();
        $this->actingAs($this->admin($associazione))->withSession(['associazione_id' => $associazione->id]);

        $this->getJson(route('soci.verifica-dati', ['codice_fiscale' => self::CF_ESTERO]))
            ->assertOk()
            ->assertJsonPath('codice_fiscale.valido', true)
            ->assertJsonPath('codice_fiscale.luogo_nascita', 'Germania')
            ->assertJsonPath('codice_fiscale.provincia_nascita', 'EE')
            ->assertJsonPath('codice_fiscale.estero', true);
    }

    public function test_verifica_dati_dal_form_di_modifica_basta_poter_modificare(): void
    {
        $associazione = Associazione::factory()->create();
        $this->seed(RolesSeeder::class);
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id]);

        // Può modificare i soci ma non crearli
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
        $utente->givePermissionTo(['soci.view', 'soci.update']);
        $this->actingAs($utente)->withSession(['associazione_id' => $associazione->id]);

        $this->getJson(route('soci.verifica-dati', ['codice_fiscale' => self::CF_MASCHIO_ROMA, 'escludi' => $socio->id]))
            ->assertOk()
            ->assertJsonPath('codice_fiscale.codice_catastale_nascita', 'H501');

        // Senza socio da escludere è la verifica della nuova iscrizione: serve la creazione
        $this->getJson(route('soci.verifica-dati', ['codice_fiscale' => self::CF_MASCHIO_ROMA]))->assertForbidden();

        // Socio di un'altra associazione: non trovato
        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->getJson(route('soci.verifica-dati', ['codice_fiscale' => self::CF_MASCHIO_ROMA, 'escludi' => $estraneo->id]))->assertNotFound();
    }

    public function test_form_socio_compila_i_vuoti_e_non_sovrascrive(): void
    {
        $associazione = Associazione::factory()->create();
        $this->actingAs($this->admin($associazione))->withSession(['associazione_id' => $associazione->id]);

        $this->post(route('soci.store'), [
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario.rossi@test.it',
            'codice_fiscale' => self::CF_MASCHIO_ROMA,
            'luogo_nascita' => 'Roma (Ostia)',
            'data_iscrizione' => OraItaliana::oggi()->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $socio = Socio::query()->where('email', 'mario.rossi@test.it')->sole();
        $this->assertSame('1985-12-10', $socio->data_nascita->toDateString());
        $this->assertSame('M', $socio->sesso);
        $this->assertSame('Roma (Ostia)', $socio->luogo_nascita);
        $this->assertSame('RM', $socio->provincia_nascita);
        $this->assertSame('H501', $socio->codice_catastale_nascita);

        // In modifica i dati scritti restano, anche se diversi: solo un avviso
        $this->put(route('soci.update', $socio), [
            'numero_socio' => $socio->numero_socio,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario.rossi@test.it',
            'codice_fiscale' => self::CF_MASCHIO_ROMA,
            'data_nascita' => '1985-12-11',
            'sesso' => 'M',
            'luogo_nascita' => 'Roma (Ostia)',
            'provincia_nascita' => 'RM',
            'data_iscrizione' => OraItaliana::oggi()->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn (string $avviso) => str_contains($avviso, 'data di nascita'));

        $this->assertSame('1985-12-11', $socio->fresh()->data_nascita->toDateString());
    }

    public function test_codice_catastale_segue_il_codice_fiscale_corretto(): void
    {
        $associazione = Associazione::factory()->create();
        $this->actingAs($this->admin($associazione))->withSession(['associazione_id' => $associazione->id]);

        $socio = Socio::factory()->create([
            'associazione_id' => $associazione->id,
            'codice_fiscale' => self::CF_MASCHIO_ROMA,
            'codice_catastale_nascita' => 'H501',
        ]);

        // Codice fiscale corretto nel form: il campo nascosto porta ancora il
        // codice catastale del codice vecchio
        $this->put(route('soci.update', $socio), [
            'numero_socio' => $socio->numero_socio,
            // Nome giusto per il codice nuovo: gli avvisi guardano anche quello
            'nome' => 'Anna',
            'cognome' => 'Bianchi',
            'email' => $socio->email,
            'codice_fiscale' => self::CF_FEMMINA_MILANO,
            'codice_catastale_nascita' => 'H501',
            'data_iscrizione' => OraItaliana::oggi()->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');

        $this->assertSame('F205', $socio->fresh()->codice_catastale_nascita);
    }

    // ------------------------------------------------------------------
    // Modulo pubblico
    // ------------------------------------------------------------------

    public function test_modulo_pubblico_compila_dal_codice_fiscale_senza_sovrascrivere(): void
    {
        $associazione = Associazione::factory()->create(['modalita_iscrizione' => Associazione::MODALITA_PREISCRIZIONE]);
        $account = Account::factory()->verificato()->create(['associazione_id' => $associazione->id]);

        $richiesta = app(FormIscrizioneService::class)->salva($account, [
            'telefono' => '3331234567',
            'codice_fiscale' => strtolower(self::CF_FEMMINA_MILANO),
            'data_nascita' => '1990-03-16', // scritta dall'iscritta: resta
            'citta' => 'Milano',
        ]);

        $socio = Socio::allTenants()->findOrFail($richiesta->socio_id);
        $this->assertSame('1990-03-16', $socio->data_nascita->toDateString());
        $this->assertSame('F', $socio->sesso);
        $this->assertSame('Milano', $socio->luogo_nascita);
        $this->assertSame('MI', $socio->provincia_nascita);
        $this->assertSame('F205', $socio->codice_catastale_nascita);
    }

    public function test_i_nuovi_campi_del_modulo_pubblico_non_sono_visibili_di_default(): void
    {
        $associazione = Associazione::factory()->create(['iscrizione_form_config' => null]);
        $schema = app(FormIscrizioneService::class)->schema($associazione);

        $visibili = collect($schema['campi_standard'])->where('visibile', true)->pluck('campo');
        $this->assertNotContains('sesso', $visibili);
        $this->assertNotContains('luogo_nascita', $visibili);
        $this->assertNotContains('provincia_nascita', $visibili);
    }

    // ------------------------------------------------------------------
    // Import
    // ------------------------------------------------------------------

    public function test_import_compila_i_vuoti_e_segnala_le_incoerenze(): void
    {
        $associazione = Associazione::factory()->create();
        $admin = $this->admin($associazione);

        $csv = implode("\n", [
            'nome,cognome,email,codice_fiscale,data_nascita,Luogo di nascita',
            'Mario,Rossi,mario.import@example.com,'.self::CF_MASCHIO_ROMA.',,',
            'Anna,Bianchi,anna.import@example.com,'.self::CF_FEMMINA_MILANO.',01/01/1991,Monza',
        ]);

        $this->actingAs($admin)->withSession(['associazione_id' => $associazione->id]);
        $this->importaSoci(UploadedFile::fake()->createWithContent('soci.csv', $csv))
            ->assertRedirect(route('soci.import'));

        $report = session('import_report');
        $this->assertSame(2, $report['creati']);
        $this->assertSame([3], array_column($report['avvisi'], 'riga'));
        $this->assertCount(2, $report['avvisi'][0]['avvisi']); // data e luogo

        $mario = Socio::query()->where('email', 'mario.import@example.com')->sole();
        $this->assertSame('1985-12-10', $mario->data_nascita->toDateString());
        $this->assertSame('Roma', $mario->luogo_nascita);

        $anna = Socio::query()->where('email', 'anna.import@example.com')->sole();
        $this->assertSame('1991-01-01', $anna->data_nascita->toDateString());
        $this->assertSame('Monza', $anna->luogo_nascita);
        $this->assertSame('F', $anna->sesso);

        // Reimport dello stesso file: i dati ricavati sono già salvati, niente cambia
        $this->importaSoci(UploadedFile::fake()->createWithContent('soci.csv', $csv))
            ->assertRedirect(route('soci.import'));

        $report = session('import_report');
        $this->assertSame(0, $report['creati']);
        $this->assertSame(0, $report['aggiornati']);
        $this->assertSame(2, $report['invariati']);
    }

    public function test_import_aggiornamento_non_sovrascrive_e_avvisa_in_anteprima(): void
    {
        $associazione = Associazione::factory()->create();
        $socio = Socio::factory()->create([
            'associazione_id' => $associazione->id,
            'numero_socio' => '010',
            'codice_fiscale' => self::CF_MASCHIO_ROMA,
            'data_nascita' => null,
            'luogo_nascita' => 'Frascati',
        ]);

        $percorso = tempnam(sys_get_temp_dir(), 'agg').'.csv';
        file_put_contents($percorso, implode("\n", [
            'numero_socio,sesso',
            '010,F',
        ]));

        $servizio = app(ImportAggiornamentoService::class);
        $anteprima = $servizio->anteprima($associazione, $percorso);

        $this->assertSame([2], array_column($anteprima['avvisi'], 'riga'));
        $campi = $anteprima['modifiche'][0]['campi'];
        $this->assertSame('1985-12-10', $campi['data_nascita']['a']);
        $this->assertSame('F', $campi['sesso']['a']);          // dal file, anche se incoerente
        $this->assertArrayNotHasKey('luogo_nascita', $campi);  // già salvato: non si tocca
        $this->assertSame('RM', $campi['provincia_nascita']['a']);

        $servizio->applica($associazione, $percorso);
        $socio->refresh();
        $this->assertSame('Frascati', $socio->luogo_nascita);
        $this->assertSame('1985-12-10', $socio->data_nascita->toDateString());

        @unlink($percorso);
    }
}
