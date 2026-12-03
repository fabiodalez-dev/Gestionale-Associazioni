<?php

namespace Tests\Feature\Soci;

use App\Http\Controllers\Soci\ImportSociController;
use App\Models\Associazione;
use App\Models\Importazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Importazioni\ImportSociABlocchi;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

/**
 * Import soci a blocchi (#57): oltre un blocco la conferma porta alla
 * pagina di avanzamento, ogni passo importa RIGHE_PER_BLOCCO righe in una
 * transazione e un passo interrotto a metà non lascia righe né doppioni.
 */
class SociImportBlocchiTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private const BLOCCO = ImportSociABlocchi::RIGHE_PER_BLOCCO;

    private Associazione $associazione;

    private Utente $admin;

    /** Il prossimo salvataggio del socio "Nome300" fallisce. */
    private bool $interrompi = false;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->utente([Utente::RUOLO_ADMIN_ASSOCIAZIONE], Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->actingAs($this->admin);
    }

    /**
     * @param  list<string>  $ruoli
     */
    private function utente(array $ruoli, string $ruolo = Utente::RUOLO_OPERATORE): Utente
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo]);
        $utente->syncRoles($ruoli);

        return $utente;
    }

    /**
     * CSV di $quanti soci (Nome1 Cognome1 socio1@example.com…); $extra
     * sostituisce righe per numero di riga del file (la 1 è l'intestazione).
     *
     * @param  array<int, string>  $extra
     */
    private function csv(int $quanti, array $extra = [], string $intestazione = 'nome,cognome,email'): UploadedFile
    {
        $righe = [$intestazione];
        foreach (range(1, $quanti) as $n) {
            $righe[] = "Nome{$n},Cognome{$n},socio{$n}@example.com";
        }

        foreach ($extra as $riga => $contenuto) {
            $righe[$riga - 1] = $contenuto;
        }

        return UploadedFile::fake()->createWithContent('soci.csv', implode("\n", $righe));
    }

    private function ultima(): Importazione
    {
        return Importazione::query()->latest()->firstOrFail();
    }

    /**
     * Passi in JSON fino alla fine, come la pagina di avanzamento.
     */
    private function completaPassi(Importazione $importazione): int
    {
        $passi = 0;

        do {
            $risposta = $this->postJson(route('soci.import.passo', $importazione))->assertOk();
            $passi++;
        } while (! $risposta->json('completata') && $passi < 100);

        return $passi;
    }

    public function test_oltre_un_blocco_la_conferma_porta_all_avanzamento_e_i_passi_completano(): void
    {
        $this->importaSoci($this->csv(450))->assertRedirect();

        $importazione = $this->ultima();
        $this->assertTrue($importazione->inCorso());
        $this->assertSame(2 + self::BLOCCO, $importazione->riga_successiva);
        $this->assertSame(451, $importazione->righe_totali);
        $this->assertSame(self::BLOCCO, Socio::query()->count());
        Storage::disk('local')->assertExists((string) $importazione->percorso_file);

        $this->get(route('soci.import.avanzamento', $importazione))
            ->assertOk()
            ->assertSee(route('soci.import.passo', $importazione), false)
            ->assertSee('44%');

        $passo = $this->postJson(route('soci.import.passo', $importazione))->assertOk();
        $passo->assertJson(['completata' => false, 'righe_lette' => 400, 'create' => 400, 'percentuale' => 88]);

        $finale = $this->postJson(route('soci.import.passo', $importazione))->assertOk();
        $finale->assertJson(['completata' => true, 'stato' => Importazione::STATO_COMPLETATA, 'righe_lette' => 450, 'create' => 450, 'scartate' => 0]);
        $finale->assertJsonPath('url_dettaglio', route('importazioni.show', $importazione));

        $importazione->refresh();
        $this->assertSame(450, Socio::query()->count());
        $this->assertNull($importazione->percorso_file);
        $this->assertNull($importazione->stato_blocchi);
        $this->assertSame([], Storage::disk('local')->allFiles('soci/import'));

        // A import concluso un altro passo non fa nulla, l'avanzamento va al dettaglio
        $this->postJson(route('soci.import.passo', $importazione))->assertJson(['completata' => true, 'create' => 450]);
        $this->get(route('soci.import.avanzamento', $importazione))->assertRedirect(route('importazioni.show', $importazione));
        $this->get(route('importazioni.show', $importazione))->assertOk();
    }

    public function test_un_passo_interrotto_a_meta_non_duplica_le_righe(): void
    {
        $this->importaSoci($this->csv(450));
        $importazione = $this->ultima();

        // Il secondo blocco si rompe alla riga del socio 300 (timeout, errore del DB…)
        $this->interrompi = true;
        Socio::creating(function (Socio $socio): void {
            if ($this->interrompi && $socio->nome === 'Nome300') {
                throw new \RuntimeException('Interruzione simulata');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->postJson(route('soci.import.passo', $importazione));
            $this->fail('Il passo doveva interrompersi');
        } catch (\RuntimeException $e) {
            $this->assertSame('Interruzione simulata', $e->getMessage());
        }

        // Niente del blocco interrotto: né soci (dal 201 al 299) né avanzamento
        $this->assertSame(self::BLOCCO, Socio::query()->count());
        $importazione->refresh();
        $this->assertSame(2 + self::BLOCCO, $importazione->riga_successiva);
        $this->assertSame(self::BLOCCO, $importazione->create);

        // Ripresa: il blocco si rifà da capo e l'import finisce senza doppioni
        $this->interrompi = false;
        $this->completaPassi($importazione);

        $this->assertSame(450, Socio::query()->count());
        $this->assertSame(450, Socio::query()->distinct()->count('email'));
        $this->assertSame(450, Socio::query()->distinct()->count('numero_socio'));
        $importazione->refresh();
        $this->assertSame([450, 450, 0], [$importazione->righe_lette, $importazione->create, $importazione->scartate]);
    }

    public function test_doppioni_e_numeri_socio_valgono_fra_blocchi_diversi(): void
    {
        // Riga 260 (secondo blocco): stessa email della riga 11 (primo blocco).
        // Riga 300: numero socio 005 scritto nel file, che la numerazione
        // automatica del primo blocco non deve occupare.
        $file = $this->csv(450, [
            1 => 'nome,cognome,email,numero_socio',
            260 => 'Nome10,Cognome10,socio10@example.com,',
            300 => 'Nome299,Cognome299,socio299@example.com,005',
        ]);

        $this->importaSoci($file);
        $importazione = $this->ultima();
        $this->completaPassi($importazione);

        $importazione->refresh();
        $this->assertSame([449, 1], [$importazione->create, $importazione->scartate]);
        $errore = $importazione->errori()->sole();
        $this->assertSame(260, $errore->riga);
        $this->assertStringContainsString('riga 11', $errore->motivo);

        $this->assertSame('Nome299', Socio::query()->where('numero_socio', '005')->sole()->nome);
        $this->assertSame(449, Socio::query()->distinct()->count('numero_socio'));
    }

    public function test_un_file_di_un_blocco_esatto_si_chiude_nella_conferma(): void
    {
        $this->importaSoci($this->csv(self::BLOCCO))->assertRedirect(route('soci.import'));

        $this->assertSame(self::BLOCCO, session('import_report')['creati']);
        $this->assertSame(self::BLOCCO, Socio::query()->count());
        $this->assertSame(Importazione::STATO_COMPLETATA, $this->ultima()->stato);
    }

    public function test_righe_vuote_in_fondo_a_un_blocco_non_chiudono_l_import(): void
    {
        // Le ultime righe del primo blocco sono vuote (una del tutto, una di
        // sole virgole): il lettore non crea celle, ma il file prosegue
        $file = $this->csv(250, [
            self::BLOCCO => ',,',
            self::BLOCCO + 1 => '',
        ]);

        $this->importaSoci($file);
        $importazione = $this->ultima();
        $this->assertTrue($importazione->inCorso());

        $this->completaPassi($importazione);

        $importazione->refresh();
        $this->assertSame(Importazione::STATO_COMPLETATA, $importazione->stato);
        $this->assertSame(248, Socio::query()->count());
        $this->assertSame([248, 248, 0], [$importazione->righe_lette, $importazione->create, $importazione->scartate]);
        $this->assertSame('Nome250', Socio::query()->where('email', 'socio250@example.com')->sole()->nome);
    }

    public function test_righe_vuote_in_fondo_al_file_chiudono_l_import(): void
    {
        $file = $this->csv(self::BLOCCO + 3, [
            self::BLOCCO + 2 => ',,',
            self::BLOCCO + 3 => '',
            self::BLOCCO + 4 => ',,',
        ]);

        $this->importaSoci($file);

        $importazione = $this->ultima();
        $this->assertSame(Importazione::STATO_COMPLETATA, $importazione->stato);
        $this->assertSame(self::BLOCCO, Socio::query()->count());
    }

    public function test_un_xlsx_con_righe_vuote_in_fondo_a_un_blocco_prosegue(): void
    {
        $foglio = new Spreadsheet;
        $celle = [['Nome', 'Cognome', 'Email']];
        foreach (range(1, 250) as $n) {
            // Righe 199-201 del file vuote: le ultime due del primo blocco e la prima del secondo
            $celle[] = in_array($n + 1, [self::BLOCCO, self::BLOCCO + 1, self::BLOCCO + 2], true)
                ? [null, null, null]
                : ["Nome{$n}", "Cognome{$n}", "socio{$n}@example.com"];
        }
        $foglio->getActiveSheet()->fromArray($celle);
        $percorso = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($foglio))->save($percorso);
        $file = new UploadedFile($percorso, 'soci.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->importaSoci($file);
        $importazione = $this->ultima();
        $this->assertTrue($importazione->inCorso());
        $this->completaPassi($importazione);

        $this->assertSame(Importazione::STATO_COMPLETATA, $importazione->fresh()->stato);
        $this->assertSame(247, Socio::query()->count());
        @unlink($percorso);
    }

    public function test_due_conferme_concorrenti_avviano_un_solo_import(): void
    {
        $caricamento = $this->post(route('soci.import.store'), ['file' => $this->csv(450)])->assertOk();
        $token = $caricamento->viewData('token');
        $this->post(route('soci.import.anteprima'), ['token' => $token, 'mappatura' => $caricamento->viewData('mappatura')])->assertOk();

        // La seconda richiesta (doppio clic, altra scheda) ha letto la
        // sessione prima che la prima la svuotasse
        $inAttesa = session('soci_import');
        $this->post(route('soci.import.conferma'), ['token' => $token])->assertRedirect();
        $importazione = $this->ultima();
        $this->assertTrue($importazione->inCorso());

        $this->withSession(['soci_import' => $inAttesa])
            ->post(route('soci.import.conferma'), ['token' => $token])
            ->assertRedirect(route('importazioni.index'))
            ->assertSessionHas('warning');

        $this->assertSame(1, Importazione::query()->count());
        $this->assertSame(self::BLOCCO, Socio::query()->count());
        Storage::disk('local')->assertExists((string) $importazione->percorso_file);

        $this->completaPassi($importazione);
        $this->assertSame(450, Socio::query()->count());
    }

    public function test_solo_chi_ha_avviato_l_import_lo_porta_avanti(): void
    {
        $this->importaSoci($this->csv(250));
        $importazione = $this->ultima();

        $altroAdmin = $this->utente([Utente::RUOLO_ADMIN_ASSOCIAZIONE], Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->actingAs($altroAdmin);
        $this->get(route('soci.import.avanzamento', $importazione))->assertNotFound();
        $this->postJson(route('soci.import.passo', $importazione))->assertNotFound();
        $this->post(route('soci.import.interrompi', $importazione))->assertNotFound();

        Role::findOrCreate('solo_lettura', 'web')->syncPermissions(['soci.view']);
        $this->actingAs($this->utente(['solo_lettura']));
        $this->postJson(route('soci.import.passo', $importazione))->assertForbidden();

        // Un'altra associazione non vede l'importazione
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $this->actingAs($estraneo);
        $this->postJson(route('soci.import.passo', $importazione))->assertNotFound();

        $this->assertSame(self::BLOCCO, Socio::query()->withoutGlobalScopes()->count());
    }

    public function test_senza_javascript_il_pulsante_continua_avanza_di_un_blocco(): void
    {
        $this->importaSoci($this->csv(450));
        $importazione = $this->ultima();

        $this->post(route('soci.import.passo', $importazione))->assertRedirect(route('soci.import.avanzamento', $importazione));
        $this->post(route('soci.import.passo', $importazione))
            ->assertRedirect(route('importazioni.show', $importazione))
            ->assertSessionHas('success');

        $this->assertSame(450, Socio::query()->count());
    }

    public function test_gli_avvisi_del_codice_fiscale_restano_fra_i_blocchi_e_compaiono_nel_resoconto(): void
    {
        // Codici fiscali di Mario Rossi (Roma, 1985) e Anna Bianchi (Milano,
        // 1990): data e luogo scritti nel file sono diversi
        $this->importaSoci($this->csv(450, [
            1 => 'nome,cognome,email,codice_fiscale,data_nascita,Luogo di nascita',
            5 => 'Mario,Rossi,mario@example.com,RSSMRA85T10H501O,01/01/1991,Monza',
            300 => 'Anna,Bianchi,anna@example.com,BNCNNA90C55F205O,01/01/1991,Monza',
        ]));

        $importazione = $this->ultima();
        $this->assertTrue($importazione->inCorso());

        $this->completaPassi($importazione);

        $importazione->refresh();
        $this->assertSame(Importazione::STATO_COMPLETATA, $importazione->stato);
        $this->assertSame(450, $importazione->create);
        $this->assertSame([5, 300], array_column($importazione->avvisi(), 'riga'));
        $this->assertCount(2, $importazione->avvisi()[1]['avvisi']); // data e luogo

        $this->get(route('importazioni.show', $importazione))
            ->assertOk()
            ->assertSee('Dati diversi dal codice fiscale')
            ->assertSeeInOrder(['Riga 5', 'data di nascita', 'Riga 300', 'luogo di nascita']);
    }

    public function test_interrompere_tiene_anche_gli_avvisi_dei_blocchi_fatti(): void
    {
        $this->importaSoci($this->csv(450, [
            1 => 'nome,cognome,email,codice_fiscale,data_nascita',
            7 => 'Anna,Bianchi,anna@example.com,BNCNNA90C55F205O,01/01/1991',
        ]));
        $importazione = $this->ultima();

        $this->post(route('soci.import.interrompi', $importazione))->assertRedirect();

        $importazione->refresh();
        $this->assertSame(Importazione::STATO_INTERROTTA, $importazione->stato);
        $this->assertSame([7], array_column($importazione->avvisi(), 'riga'));
    }

    public function test_interrompere_tiene_i_blocchi_fatti_e_cancella_il_file(): void
    {
        $this->importaSoci($this->csv(450));
        $importazione = $this->ultima();
        $percorso = (string) $importazione->percorso_file;

        $this->post(route('soci.import.interrompi', $importazione))
            ->assertRedirect(route('importazioni.show', $importazione))
            ->assertSessionHas('warning');

        $importazione->refresh();
        $this->assertSame(Importazione::STATO_INTERROTTA, $importazione->stato);
        Storage::disk('local')->assertMissing($percorso);

        $this->postJson(route('soci.import.passo', $importazione))->assertJson(['completata' => true]);
        $this->assertSame(self::BLOCCO, Socio::query()->count());
        $this->get(route('importazioni.show', $importazione))->assertOk()->assertSee('Import interrotto');
    }

    public function test_gli_import_abbandonati_vengono_chiusi(): void
    {
        $this->importaSoci($this->csv(250));
        $importazione = $this->ultima();

        $this->travel(ImportSociABlocchi::ORE_ABBANDONO - 1)->hours();
        $this->artisan('importazioni:chiudi-abbandonate')->assertSuccessful();
        $this->assertTrue($importazione->fresh()->inCorso());

        $this->travel(2)->hours();
        $this->artisan('importazioni:chiudi-abbandonate')->expectsOutputToContain('Import interrotti: 1')->assertSuccessful();
        $this->assertSame(Importazione::STATO_INTERROTTA, $importazione->fresh()->stato);
        $this->assertSame([], Storage::disk('local')->allFiles('soci/import'));
    }

    public function test_l_anteprima_di_un_file_lungo_valuta_solo_le_prime_righe(): void
    {
        $max = ImportSociController::ANTEPRIMA_MAX_RIGHE;
        $caricamento = $this->post(route('soci.import.store'), ['file' => $this->csv($max + 50)])->assertOk();

        $anteprima = $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ])->assertOk();

        $this->assertTrue($anteprima->viewData('parziale'));
        $this->assertSame($max, $anteprima->viewData('righeLette'));
        $this->assertSame($max, $anteprima->viewData('totali')['crea']);
        $anteprima->assertSee('i totali sopra valgono per le prime');
    }

    public function test_un_xlsx_si_legge_a_blocchi_solo_dal_primo_foglio(): void
    {
        $foglio = new Spreadsheet;
        $celle = [['Nome', 'Cognome', 'Email', 'Numero socio']];
        foreach (range(1, 250) as $n) {
            $celle[] = ["Nome{$n}", "Cognome{$n}", "socio{$n}@example.com", $n === 240 ? '7' : null];
        }
        $foglio->getActiveSheet()->fromArray($celle);
        // Un secondo foglio non è di soci e resta fuori
        $foglio->createSheet()->setCellValue('A1', 'Altro');
        $percorso = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($foglio))->save($percorso);

        $file = new UploadedFile($percorso, 'soci.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->importaSoci($file);

        $importazione = $this->ultima();
        $this->assertTrue($importazione->inCorso());
        $this->assertSame('Xlsx', $importazione->formato_file);
        $this->assertSame(251, $importazione->righe_totali);
        $this->assertSame(['7' => true], $importazione->stato_blocchi['numeri']);

        $this->completaPassi($importazione);

        $this->assertSame(250, Socio::query()->count());
        $this->assertSame('Nome240', Socio::query()->where('numero_socio', '7')->sole()->nome);
        $this->assertSame(250, Socio::query()->distinct()->count('numero_socio'));
        @unlink($percorso);
    }
}
