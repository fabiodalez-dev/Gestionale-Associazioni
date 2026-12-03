<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Services\Soci\AbbinamentoSocio;
use App\Services\Soci\SocioActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

class SociImportIdempotenteTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private const CF_MARIO = 'RSSMRA80A01H501U';

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
        $this->actingAs($this->admin);
    }

    /**
     * @param  list<string>  $righe
     */
    private function csv(array $righe): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('soci.csv', implode("\n", $righe));
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return session('import_report');
    }

    public function test_doppio_import_non_crea_doppioni_ne_modifica_nulla(): void
    {
        $file = [
            'nome,cognome,email,codice_fiscale,telefono,stato,data_iscrizione',
            'Mario,Rossi,mario@example.com,'.self::CF_MARIO.',3331234567,Sospeso,2024-03-01',
            'Anna,Bianchi,anna@example.com,,,,',
        ];

        $this->importaSoci($this->csv($file))->assertRedirect(route('soci.import'));
        $this->assertSame([2, 0, 0], [$this->report()['creati'], $this->report()['aggiornati'], $this->report()['invariati']]);

        $mario = Socio::query()->where('email', 'mario@example.com')->sole();
        $aggiornatoIl = $mario->updated_at;
        $this->travel(1)->days();

        $this->importaSoci($this->csv($file))->assertRedirect(route('soci.import'));

        $this->assertSame(2, Socio::query()->count());
        $this->assertSame([0, 0, 2], [$this->report()['creati'], $this->report()['aggiornati'], $this->report()['invariati']]);
        $this->assertSame([], $this->report()['errori']);
        $this->assertEquals($aggiornatoIl, $mario->fresh()->updated_at);
    }

    public function test_cella_vuota_non_cancella_il_dato_e_i_default_non_valgono_in_aggiornamento(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario@example.com',
            'telefono' => '3330000000',
            'stato' => Socio::STATO_SOSPESO,
            'data_iscrizione' => '2020-05-05',
            'citta' => 'Roma',
        ]);

        $this->importaSoci($this->csv([
            'nome,cognome,email,telefono,stato,data_iscrizione,citta',
            'Mario,Rossi,mario@example.com,,,,Milano',
        ]));

        $this->assertSame(1, $this->report()['aggiornati']);
        $socio->refresh();
        $this->assertSame('3330000000', $socio->telefono);
        $this->assertSame(Socio::STATO_SOSPESO, $socio->stato);
        $this->assertSame('2020-05-05', $socio->data_iscrizione->toDateString());
        $this->assertSame('Milano', $socio->citta);

        $this->assertDatabaseHas('storico_attivita_socio', [
            'socio_id' => $socio->id,
            'tipo_attivita' => SocioActivityLogger::TIPO_MODIFICA_ANAGRAFICA,
        ]);
    }

    public function test_il_match_per_codice_fiscale_aggiorna_l_email(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'vecchia@example.com',
            'codice_fiscale' => self::CF_MARIO,
        ]);

        $caricamento = $this->post(route('soci.import.store'), ['file' => $this->csv([
            'nome,cognome,email,codice_fiscale',
            'Mario,Rossi,nuova@example.com,'.strtolower(self::CF_MARIO),
        ])]);
        $anteprima = $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ]);
        $this->assertSame('aggiorna', $anteprima->viewData('righe')[0]['azione']);
        $anteprima->assertSee('Aggiorna');

        $this->post(route('soci.import.conferma'), ['token' => $caricamento->viewData('token')]);

        $this->assertSame(1, Socio::query()->count());
        $this->assertSame('nuova@example.com', $socio->fresh()->email);
        $this->assertSame(1, $this->report()['aggiornati']);
    }

    public function test_conflitto_tra_codice_fiscale_ed_email_scarta_la_riga(): void
    {
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'email' => 'a@example.com',
            'codice_fiscale' => self::CF_MARIO,
        ]);
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'email' => 'b@example.com',
        ]);

        $this->importaSoci($this->csv([
            'nome,cognome,email,codice_fiscale',
            'Mario,Rossi,b@example.com,'.self::CF_MARIO,
        ]));

        $report = $this->report();
        $this->assertSame([0, 0], [$report['creati'], $report['aggiornati']]);
        $this->assertCount(1, $report['errori']);
        $this->assertStringContainsString('Socio ambiguo', $report['errori'][0]['errori'][0]);
        $this->assertSame('a@example.com', Socio::query()->whereNotNull('codice_fiscale')->value('email'));
    }

    public function test_socio_eliminato_scarta_la_riga(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario@example.com',
        ]);
        $socio->delete();

        $this->importaSoci($this->csv([
            'nome,cognome,email,citta',
            'Mario,Rossi,mario@example.com,Milano',
        ]));

        $report = $this->report();
        $this->assertSame(0, $report['creati']);
        $this->assertStringContainsString('cestino', $report['errori'][0]['errori'][0]);
        $this->assertSame(0, Socio::query()->count());
        $this->assertNotSame('Milano', Socio::query()->withTrashed()->find($socio->id)->citta);
    }

    public function test_email_di_un_altra_persona_non_rinomina_il_socio(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Marco',
            'cognome' => 'Esposito',
            'email' => 'marco@example.com',
        ]);

        $this->importaSoci($this->csv([
            'nome,cognome,email',
            'Paolo,Conti,marco@example.com',
        ]));

        $this->assertStringContainsString('altra persona', $this->report()['errori'][0]['errori'][0]);
        $this->assertSame('Marco', $socio->fresh()->nome);
    }

    public function test_email_di_famiglia_non_rinomina_il_socio_con_lo_stesso_cognome(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'famiglia.rossi@example.com',
        ]);

        $this->importaSoci($this->csv([
            'nome,cognome,email',
            'Luigi,Rossi,famiglia.rossi@example.com',
        ]));

        $this->assertStringContainsString('altra persona', $this->report()['errori'][0]['errori'][0]);
        $this->assertSame('Mario', $socio->fresh()->nome);
    }

    public function test_numero_socio_con_il_nome_corretto_aggiorna_il_socio(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mraio',
            'cognome' => 'Rossi',
            'numero_socio' => '777',
        ]);

        $this->importaSoci($this->csv([
            'numero_socio,nome,cognome,email',
            '777,Mario,Rossi,',
        ]));

        $this->assertSame([], $this->report()['errori']);
        $this->assertSame('Mario', $socio->fresh()->nome);
    }

    public function test_export_reimportato_con_email_corregge_il_refuso_nel_nome(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mraio',
            'cognome' => 'Rossi',
            'numero_socio' => '778',
            'email' => 'mario.rossi@example.com',
            'codice_fiscale' => null,
        ]);

        // Abbinata per email, ma con lo stesso numero socio: è l'export
        $this->importaSoci($this->csv([
            'numero_socio,nome,cognome,email',
            '778,Mario,Rossi,mario.rossi@example.com',
        ]));

        $this->assertSame([], $this->report()['errori']);
        $this->assertSame('Mario', $socio->fresh()->nome);
    }

    public function test_campo_personalizzato_aggiornato_e_riga_ripetuta_scartata(): void
    {
        $campo = CampoPersonalizzato::create([
            'associazione_id' => $this->associazione->id,
            'nome_campo' => 'Taglia',
            'tipo_campo' => 'text',
        ]);
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario@example.com',
        ]);

        $this->importaSoci($this->csv([
            'nome,cognome,email,taglia',
            'Mario,Rossi,mario@example.com,XL',
            'Mario,Rossi,MARIO@example.com,L',
        ]));

        $report = $this->report();
        $this->assertSame(1, $report['aggiornati']);
        $this->assertSame([3], array_column($report['errori'], 'riga'));
        $this->assertSame('XL', ValoreCampoPersonalizzato::query()->where('socio_id', $socio->id)->where('campo_id', $campo->id)->value('valore'));
    }

    public function test_abbinamento_segue_l_ordine_indicato(): void
    {
        $perCf = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_fiscale' => self::CF_MARIO, 'numero_socio' => '010']);
        $perNumero = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '020']);

        $abbinamento = new AbbinamentoSocio;
        $dati = ['codice_fiscale' => strtolower(self::CF_MARIO), 'email' => null, 'numero_socio' => '020'];

        $predefinito = $abbinamento->trova($this->associazione->id, $dati);
        $this->assertSame($perCf->id, $predefinito['socio']->id);
        $this->assertSame('codice_fiscale', $predefinito['chiave']);
        $this->assertSame($perNumero->id, $predefinito['conflitti']['numero_socio']->id);

        $perNumeroPrima = $abbinamento->trova($this->associazione->id, $dati, ['numero_socio', 'codice_fiscale']);
        $this->assertSame($perNumero->id, $perNumeroPrima['socio']->id);

        // Un'altra associazione non viene mai abbinata
        $this->assertNull($abbinamento->trova(Associazione::factory()->create()->id, $dati)['socio']);
    }

    public function test_numero_automatico_salta_i_numeri_scritti_nel_file(): void
    {
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '004', 'email' => 'quattro@example.com']);
        $esistente = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '001', 'nome' => 'Luca', 'cognome' => 'Verdi', 'email' => 'luca@example.com']);

        // Il prossimo numero libero è 005: la riga 2 non lo porta, la riga 3
        // lo scrive esplicitamente, la riga 4 sposta un socio esistente su 006
        $this->importaSoci($this->csv([
            'nome,cognome,email,numero_socio',
            'Anna,Bianchi,anna@example.com,',
            'Paolo,Neri,paolo@example.com,005',
            'Luca,Verdi,luca@example.com,006',
        ]))->assertRedirect(route('soci.import'));

        $report = $this->report();
        $this->assertSame([], $report['errori']);
        $this->assertSame([2, 1], [$report['creati'], $report['aggiornati']]);
        $this->assertSame('005', Socio::query()->where('email', 'paolo@example.com')->value('numero_socio'));
        $this->assertSame('006', $esistente->fresh()->numero_socio);
        $this->assertSame('007', Socio::query()->where('email', 'anna@example.com')->value('numero_socio'));
    }
}
