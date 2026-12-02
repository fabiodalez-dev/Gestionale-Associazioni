<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SociImportAnteprimaTest extends TestCase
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

        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'email' => 'gia.presente@example.com',
            'numero_socio' => '001',
        ]);
    }

    /**
     * Upload + anteprima con la mappatura proposta.
     */
    private function anteprima(string $csv): TestResponse
    {
        $caricamento = $this->actingAs($this->admin)->post(route('soci.import.store'), [
            'file' => UploadedFile::fake()->createWithContent('soci.csv', $csv),
        ])->assertOk();

        return $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ]);
    }

    private function csvConErrori(): string
    {
        return implode("\n", [
            'nome,cognome,email,codice_fiscale,telefono',
            'Mario,Rossi,mario@example.com,,333 123.45-67',      // 2: valida
            'Luigi,Verdi,non-una-email,,',                       // 3: email non valida
            'Gianni,Neri,gia.presente@example.com,,',            // 4: email già di un altro socio
            'Mario,Bis,MARIO@example.com,,',                     // 5: email ripetuta nel file
            'Carla,Blu,carla@example.com,RSSMRA85T10A562X,',     // 6: codice fiscale non valido
            'Anna,Bianchi,anna@example.com,,0039 02 1234',       // 7: valida
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function conteggi(): array
    {
        $conteggi = [
            'soci' => Socio::query()->withoutGlobalScopes()->count(),
            'storico' => DB::table('storico_attivita_socio')->count(),
        ];

        if (Schema::hasTable('activity_log')) {
            $conteggi['activity_log'] = DB::table('activity_log')->count();
        }

        return $conteggi;
    }

    public function test_anteprima_non_scrive_nulla(): void
    {
        $prima = $this->conteggi();

        $risposta = $this->anteprima($this->csvConErrori());

        $risposta->assertOk()
            ->assertViewIs('soci.import-anteprima')
            ->assertSee('Nuovo socio')
            ->assertSee('Scartata')
            ->assertSee('table-danger', false);

        $this->assertSame(['crea' => 2, 'aggiorna' => 0, 'invariato' => 0, 'scarta' => 4], $risposta->viewData('totali'));
        $this->assertSame($prima, $this->conteggi());

        // Nessun numero progressivo consumato: il primo socio importato prende il 002
        $this->post(route('soci.import.conferma'), ['token' => $risposta->viewData('token')])
            ->assertRedirect(route('soci.import'));
        $this->assertSame('002', Socio::query()->where('email', 'mario@example.com')->value('numero_socio'));
        $this->assertSame('003', Socio::query()->where('email', 'anna@example.com')->value('numero_socio'));
    }

    public function test_errori_dell_anteprima_uguali_a_quelli_dell_import_reale(): void
    {
        $risposta = $this->anteprima($this->csvConErrori());

        $erroriAnteprima = collect($risposta->viewData('righe'))
            ->where('azione', 'scarta')
            ->mapWithKeys(fn ($riga) => [$riga['riga'] => array_merge(...array_values($riga['errori']))])
            ->all();

        $this->assertSame([3, 4, 5, 6], array_keys($erroriAnteprima));
        $this->assertArrayHasKey('email', $risposta->viewData('righe')[3]['errori']);
        $this->assertStringContainsString('ripetuto nel file', $risposta->viewData('righe')[3]['errori']['email'][0]);
        $this->assertArrayHasKey('codice_fiscale', $risposta->viewData('righe')[4]['errori']);

        $this->post(route('soci.import.conferma'), ['token' => $risposta->viewData('token')]);

        $report = session('import_report');
        $erroriReali = collect($report['errori'])->mapWithKeys(fn ($e) => [$e['riga'] => $e['errori']])->all();

        $this->assertSame($erroriAnteprima, $erroriReali);
        $this->assertSame(2, $report['creati']);

        // Telefono normalizzato, anche nell'import reale
        $this->assertSame('3331234567', Socio::query()->where('email', 'mario@example.com')->value('telefono'));
        $this->assertSame('+39021234', Socio::query()->where('email', 'anna@example.com')->value('telefono'));
    }

    public function test_anteprima_mostra_dieci_righe_e_i_totali_di_tutto_il_file(): void
    {
        $righe = ['nome,cognome,email'];
        foreach (range(1, 15) as $n) {
            $righe[] = "Nome{$n},Cognome{$n},socio{$n}@example.com";
        }
        $righe[] = 'Senza,Email,';

        $risposta = $this->anteprima(implode("\n", $righe))->assertOk();

        $this->assertCount(10, $risposta->viewData('righe'));
        $this->assertSame(16, $risposta->viewData('righeLette'));
        $this->assertSame(['crea' => 15, 'aggiorna' => 0, 'invariato' => 0, 'scarta' => 1], $risposta->viewData('totali'));
    }

    public function test_token_errato_o_scaduto_viene_rifiutato_in_conferma(): void
    {
        $risposta = $this->anteprima($this->csvConErrori());
        $token = $risposta->viewData('token');

        $this->post(route('soci.import.conferma'), ['token' => '00000000-0000-4000-8000-000000000000'])
            ->assertRedirect(route('soci.import'))
            ->assertSessionHas('error');

        $this->post(route('soci.import.conferma'), ['token' => 'non-un-uuid'])
            ->assertSessionHasErrors('token');

        $this->travel(61)->minutes();

        $this->post(route('soci.import.conferma'), ['token' => $token])
            ->assertRedirect(route('soci.import'))
            ->assertSessionHas('error');

        $this->assertSame(1, Socio::query()->count());
        $this->assertSame([], Storage::disk('local')->files('soci/import'));
    }
}
