<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SociImportMappaturaTest extends TestCase
{
    use RefreshDatabase;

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
    }

    private function file(): UploadedFile
    {
        $csv = implode("\n", [
            "\u{FEFF}First name;Last name;E-mail;C.F.;Città;Taglia maglietta;Colonna ignota",
            'Mario;Rossi;mario.rossi@example.com;RSSMRA80A01H501U;Roma;XL;boh',
            'Anna;Bianchi;anna.bianchi@example.com;;Milano;;',
        ]);

        return UploadedFile::fake()->createWithContent('soci.csv', $csv);
    }

    public function test_upload_mostra_la_mappatura_preselezionata_senza_scrivere_nulla(): void
    {
        $taglia = CampoPersonalizzato::create([
            'associazione_id' => $this->associazione->id,
            'nome_campo' => 'Taglia maglietta',
            'tipo_campo' => 'text',
        ]);

        $risposta = $this->actingAs($this->admin)->post(route('soci.import.store'), ['file' => $this->file()]);

        $risposta->assertOk()
            ->assertViewIs('soci.import-mappatura')
            ->assertSee('Last name')
            ->assertSee('Taglia maglietta');

        $this->assertSame([
            0 => 'nome',
            1 => 'cognome',
            2 => 'email',
            3 => 'codice_fiscale',
            4 => 'citta',
            5 => 'cp:'.$taglia->id,
            6 => null,
        ], $risposta->viewData('mappatura'));

        $this->assertSame(0, Socio::query()->count());
        $this->assertCount(1, Storage::disk('local')->files('soci/import'));
    }

    public function test_conferma_importa_con_la_mappatura_e_salva_i_campi_personalizzati(): void
    {
        $taglia = CampoPersonalizzato::create([
            'associazione_id' => $this->associazione->id,
            'nome_campo' => 'Taglia maglietta',
            'tipo_campo' => 'text',
        ]);

        $caricamento = $this->actingAs($this->admin)->post(route('soci.import.store'), ['file' => $this->file()]);

        $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ])->assertOk()->assertViewIs('soci.import-anteprima');

        $this->post(route('soci.import.conferma'), ['token' => $caricamento->viewData('token')])
            ->assertRedirect(route('soci.import'));

        $this->assertSame(2, session('import_report')['creati']);

        $mario = Socio::query()->where('email', 'mario.rossi@example.com')->sole();
        $this->assertSame('Rossi', $mario->cognome);
        $this->assertSame('RSSMRA80A01H501U', $mario->codice_fiscale);
        $this->assertSame('Roma', $mario->citta);
        $this->assertSame('XL', ValoreCampoPersonalizzato::query()
            ->where('socio_id', $mario->id)->where('campo_id', $taglia->id)->value('valore'));

        // La cella vuota non crea un valore
        $anna = Socio::query()->where('email', 'anna.bianchi@example.com')->sole();
        $this->assertFalse(ValoreCampoPersonalizzato::query()->where('socio_id', $anna->id)->exists());

        // Il file parcheggiato viene cancellato
        $this->assertSame([], Storage::disk('local')->files('soci/import'));
    }

    public function test_senza_colonna_email_basta_il_codice_fiscale(): void
    {
        $csv = "Nome;Cognome;Codice fiscale\nMario;Rossi;RSSMRA80A01H501U";
        $token = $this->actingAs($this->admin)->post(route('soci.import.store'), ['file' => UploadedFile::fake()->createWithContent('soci.csv', $csv)])->viewData('token');
        $this->post(route('soci.import.anteprima'), ['token' => $token, 'mappatura' => [0 => 'nome', 1 => 'cognome', 2 => 'codice_fiscale']])
            ->assertOk()->assertViewIs('soci.import-anteprima');
        $this->post(route('soci.import.conferma'), ['token' => $token]);
        $this->assertNull(Socio::query()->where('codice_fiscale', 'RSSMRA80A01H501U')->sole()->email);
    }

    public function test_mappatura_non_valida_viene_rifiutata_e_ripresentata(): void
    {
        $caricamento = $this->actingAs($this->admin)->post(route('soci.import.store'), ['file' => $this->file()]);
        $token = $caricamento->viewData('token');

        // Doppione + campo obbligatorio mancante (email)
        $risposta = $this->post(route('soci.import.anteprima'), [
            'token' => $token,
            'mappatura' => [0 => 'nome', 1 => 'cognome', 2 => 'cognome'],
        ]);
        $risposta->assertOk()->assertViewIs('soci.import-mappatura');
        $errori = implode(' ', $risposta->viewData('erroriMappatura'));
        $this->assertStringContainsString('più colonne', $errori);
        $this->assertStringContainsString('Email', $errori);

        // Campo non ammesso: un campo personalizzato di un'altra associazione
        $estraneo = CampoPersonalizzato::create([
            'associazione_id' => Associazione::factory()->create()->id,
            'nome_campo' => 'Altro',
            'tipo_campo' => 'text',
        ]);
        $risposta = $this->post(route('soci.import.anteprima'), [
            'token' => $token,
            'mappatura' => [0 => 'nome', 1 => 'cognome', 2 => 'email', 5 => 'cp:'.$estraneo->id],
        ]);
        $this->assertStringContainsString('non ammesso', implode(' ', $risposta->viewData('erroriMappatura')));
        $this->assertSame(0, Socio::query()->count());

        // Con una mappatura rifiutata la conferma non parte
        $this->post(route('soci.import.conferma'), ['token' => $token])
            ->assertRedirect(route('soci.import'))->assertSessionHas('error');
        $this->assertSame(0, Socio::query()->count());

        // Mappatura corretta: stesso token, anteprima e import eseguito
        $caricamento = $this->post(route('soci.import.store'), ['file' => $this->file()]);
        $token = $caricamento->viewData('token');
        $this->post(route('soci.import.anteprima'), [
            'token' => $token,
            'mappatura' => [0 => 'nome', 1 => 'cognome', 2 => 'email'],
        ])->assertOk();
        $this->post(route('soci.import.conferma'), ['token' => $token])->assertRedirect(route('soci.import'));
        $this->assertSame(2, Socio::query()->count());
    }

    public function test_token_errato_o_scaduto_viene_rifiutato(): void
    {
        $caricamento = $this->actingAs($this->admin)->post(route('soci.import.store'), ['file' => $this->file()]);

        $this->post(route('soci.import.anteprima'), [
            'token' => '00000000-0000-4000-8000-000000000000',
            'mappatura' => $caricamento->viewData('mappatura'),
        ])->assertRedirect(route('soci.import'))->assertSessionHas('error');

        $this->travel(2)->hours();

        $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ])->assertRedirect(route('soci.import'))->assertSessionHas('error');

        $this->assertSame(0, Socio::query()->count());
        $this->assertSame([], Storage::disk('local')->files('soci/import'));
    }

    public function test_righe_vuote_non_spostano_la_numerazione_degli_errori(): void
    {
        $csv = implode("\n", [
            'nome,cognome,email',
            'Mario,Rossi,mario@example.com',
            ',,',
            'Luigi,Verdi,non-una-email',
        ]);

        $this->actingAs($this->admin)->post(route('soci.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('soci.csv', $csv),
        ]);
        $this->post(route('soci.import.anteprima'), [
            'token' => session('soci_import')['token'],
            'mappatura' => [0 => 'nome', 1 => 'cognome', 2 => 'email'],
        ]);
        $this->post(route('soci.import.conferma'), ['token' => session('soci_import')['token']]);

        $report = session('import_report');
        $this->assertSame(1, $report['creati']);
        $this->assertSame([4], array_column($report['errori'], 'riga'));
    }
}
